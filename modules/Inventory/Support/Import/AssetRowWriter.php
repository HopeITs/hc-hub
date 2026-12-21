<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Assets\UpdateAsset;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Disposals\DecideDisposal;
use Modules\Inventory\Actions\Disposals\RequestDisposal;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;

/**
 * Writes one understood row (AssetRow) through the Actions, as the run's
 * account, each in its own savepoint (I10):
 *
 * - create: a new asset (CreateAsset, tag in sheet order), its past holders,
 *   its custody (AssignAsset with the sheet's date) and Broken / Missing
 *   (ReportAssetCondition);
 * - claim: a city tab takes over an asset another tab placed at the same
 *   city and center and nobody has touched since: its fields win, then its
 *   status and holder are applied as for a new asset (UpdateAsset,
 *   ReportAssetCondition, AssignAsset); the city and center never change;
 * - enrich: another tab fills the blank fields of an asset, adds its note
 *   lines and past holders, and changes nothing else;
 * - dispose: a sold or disposed row is requested (RequestDisposal, as the
 *   run's account) and approved (DecideDisposal, as the approver).
 *
 * A holder AssignAsset refuses (inactive, in another city) is dropped: the
 * savepoint is rolled back and the row written again without the custody.
 */
final class AssetRowWriter
{
    /** The fields another tab may fill when the asset has none. */
    private const array BlankFields = ['brand', 'model', 'specs', 'purchased_at', 'entered_at', 'invoice_number'];

    /** The fields a city tab's value wins for, when it has one. */
    private const array CityFields = ['brand', 'model', 'specs', 'purchased_at', 'entered_at', 'invoice_number', 'program_id'];

    /** The Action a write was in when it threw: create, update, assign, report or dispose. */
    private string $stage = 'create';

    public function __construct(
        private readonly CreateAsset $createAsset,
        private readonly UpdateAsset $updateAsset,
        private readonly AssignAsset $assignAsset,
        private readonly ReportAssetCondition $reportCondition,
        private readonly RequestDisposal $requestDisposal,
        private readonly DecideDisposal $decideDisposal,
        private readonly PastCustodyWriter $pastCustodies,
    ) {}

    /**
     * @return array{status: AssetStatus, withHolder: bool, history: int}
     *
     * @throws AuthorizationException
     * @throws InvalidAssetState
     */
    public function create(AssetRow $row, int $number, AssetImportRun $run): array
    {
        return $this->withHolderFallback($row, fn (bool $withHolder): array => DB::transaction(function () use ($row, $number, $run, $withHolder): array {
            $asset = $this->newAsset($row, $number, $run, $withHolder);
            $history = $this->pastCustodies->add($asset, $row->pastHolders);

            return ['status' => $this->applyStatus($asset, $row, $withHolder), 'withHolder' => $withHolder, 'history' => $history];
        }));
    }

    /**
     * @return array{status: AssetStatus, withHolder: bool, history: int}
     *
     * @throws AuthorizationException
     * @throws InvalidAssetState
     */
    public function claim(Asset $asset, AssetRow $row, int $number, AssetImportRun $run): array
    {
        return $this->withHolderFallback($row, fn (bool $withHolder): array => DB::transaction(function () use ($asset, $row, $number, $run, $withHolder): array {
            $this->stage = 'update';
            $changes = ['category_id' => $row->data['category_id'], 'condition' => $row->condition];

            foreach (self::CityFields as $field) {
                if (($row->data[$field] ?? null) !== null) {
                    $changes[$field] = $row->data[$field];
                }
            }

            $this->updateAsset->handle($asset, [...$changes, 'notes' => ImportNotes::merge($asset->notes, $row->ownNotes(), $row->notes, $run->tabs)]);

            $claimed = Asset::query()->findOrFail($asset->id);
            $claimed->forceFill(['legacy_source' => $run->source, 'legacy_row' => $number, 'holder_label' => $this->holderLabel($row, $withHolder)])->save();
            $history = $this->pastCustodies->add($claimed, $row->pastHolders);

            if (in_array($claimed->status, [AssetStatus::Broken, AssetStatus::Missing], true) && $claimed->status !== $this->target($row, $withHolder)) {
                $this->stage = 'report';
                $claimed = $this->reportCondition->handle($claimed, AssetStatus::InStock, null);
            }

            return ['status' => $this->applyStatus($claimed, $row, $withHolder), 'withHolder' => $withHolder, 'history' => $history];
        }));
    }

    /**
     * @return array{changed: bool, history: int}
     *
     * @throws AuthorizationException
     * @throws InvalidAssetState
     */
    public function enrich(Asset $asset, AssetRow $row, AssetImportRun $run): array
    {
        return DB::transaction(function () use ($asset, $row, $run): array {
            $this->stage = 'update';
            $changes = [];

            foreach (self::BlankFields as $field) {
                if ($asset->getAttribute($field) === null && ($row->data[$field] ?? null) !== null) {
                    $changes[$field] = $row->data[$field];
                }
            }

            $notes = ImportNotes::merge($asset->notes, null, $row->notes, $run->tabs);

            if ($notes !== $asset->notes) {
                $changes['notes'] = $notes;
            }

            if ($changes !== []) {
                $this->updateAsset->handle($asset, $changes);
            }

            $history = $this->pastCustodies->add($asset, $row->pastHolders);

            return ['changed' => $changes !== [] || $history > 0, 'history' => $history];
        });
    }

    /**
     * Take the asset (created in stock first when no tab has it) out of the
     * register: requested as the run's account, approved as the approver.
     *
     * @return bool whether the asset was created
     *
     * @throws AuthorizationException
     * @throws InvalidAssetState
     */
    public function dispose(?Asset $asset, AssetRow $row, int $number, AssetImportRun $run): bool
    {
        if ($row->disposal === null || $row->sale === null || $run->approver === null) {
            throw new LogicException('Only a complete sold or disposed row is disposed, and only with an approver.');
        }

        [$type, $sale, $approver] = [$row->disposal, $row->sale, $run->approver];

        return DB::transaction(function () use ($asset, $row, $number, $run, $type, $sale, $approver): bool {
            $created = $asset === null;
            $asset ??= $this->newAsset($row, $number, $run, false);
            $this->pastCustodies->add($asset, $row->pastHolders);

            $this->stage = 'dispose';
            $disposal = $this->requestDisposal->handle($asset, $type, $sale);
            Auth::setUser($approver);

            try {
                $this->decideDisposal->handle($disposal, true);
            } finally {
                Auth::setUser($run->actor);
            }

            return $created;
        });
    }

    /**
     * Run a write with the row's custody; when AssignAsset refuses the holder
     * run it again without one.
     *
     * @param  callable(bool): array{status: AssetStatus, withHolder: bool, history: int}  $write
     * @return array{status: AssetStatus, withHolder: bool, history: int}
     */
    private function withHolderFallback(AssetRow $row, callable $write): array
    {
        $withHolder = $row->holderType !== null;

        try {
            return $write($withHolder);
        } catch (InvalidAssetState $e) {
            if (! $withHolder || $this->stage !== 'assign') {
                throw $e;
            }

            return $write(false);
        }
    }

    private function newAsset(AssetRow $row, int $number, AssetImportRun $run, bool $withHolder): Asset
    {
        $this->stage = 'create';

        return $this->createAsset->handle([
            ...$row->data,
            'notes' => ImportNotes::merge(null, $row->ownNotes(), $row->notes, $run->tabs),
            'holder_label' => $this->holderLabel($row, $withHolder),
            'legacy_source' => $run->source,
            'legacy_row' => $number,
        ]);
    }

    /**
     * Open the row's custody and set Broken / Missing; returns the status the
     * asset ends in.
     */
    private function applyStatus(Asset $asset, AssetRow $row, bool $withHolder): AssetStatus
    {
        $status = $asset->status;

        if ($withHolder && $row->holderType !== null) {
            $this->stage = 'assign';
            $this->assignAsset->handle($asset, $row->holderType, $row->holderId, $row->condition, handedAt: $row->handedAt, confirmed: true);
            $status = AssetStatus::InUse;
        }

        if (($row->status === AssetStatus::Broken || $row->status === AssetStatus::Missing) && $status !== $row->status) {
            $this->stage = 'report';
            $this->reportCondition->handle($asset, $row->status, null);

            return $row->status;
        }

        return $status;
    }

    /**
     * The status a row puts its asset in.
     */
    private function target(AssetRow $row, bool $withHolder): AssetStatus
    {
        return match (true) {
            $row->status === AssetStatus::Broken, $row->status === AssetStatus::Missing => $row->status,
            $withHolder && $row->holderType !== null => AssetStatus::InUse,
            default => AssetStatus::InStock,
        };
    }

    /**
     * The text kept as `holder_label`: none while a custody is opened; the
     * unmatched name or team otherwise; the holder cell when AssignAsset
     * refused the holder.
     */
    private function holderLabel(AssetRow $row, bool $withHolder): ?string
    {
        if ($withHolder) {
            return null;
        }

        if ($row->holderType === null) {
            return $row->holderLabel;
        }

        return $row->holderText === '' ? null : mb_substr($row->holderText, 0, 255);
    }
}
