<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Audits;

use App\Notifications\ActivityRecorder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\AuditSummary;

/**
 * Closes an audit and applies what it found (contracts §5, I14), in ONE
 * transaction. Items without a result block the close unless
 * `$markRestMissing` confirms they are missing (a contract deviation: the
 * prompt asks for that explicit confirmation). Then: Found sets the asset's
 * `last_verified_at` / `last_verified_by` (no activity); Missing makes it
 * Missing and Damaged makes it Broken, one `inventory_asset.audit_missing` /
 * `.audit_damaged` activity each. The transition follows
 * ReportAssetCondition::isAllowed(), but ReportAssetCondition::handle() is not
 * called: its gate needs `inventory.assign`, which an auditor may lack, and
 * the audit's own `inventory.audit` ability already covers this write. An
 * asset whose status no longer allows the change (disposed meanwhile) or that
 * was deleted, one outside the cities the closer may audit, or one that is
 * in transit at close is skipped and counted (Audit::$closeOutcome, and the `closed`
 * activity). Locks: the audit row, then the asset rows in ascending id.
 * Logs one `inventory_audit.closed` activity with the counts.
 */
final class CloseAudit
{
    private const int LockChunk = 500;

    /**
     * @throws InvalidAssetState
     */
    public function handle(Audit $audit, bool $markRestMissing = false): Audit
    {
        Gate::authorize('close', $audit);

        return DB::transaction(function () use ($audit, $markRestMissing): Audit {
            $locked = Audit::query()->lockForUpdate()->findOrFail($audit->id);

            if (! $locked->isOpen()) {
                throw InvalidAssetState::auditClosed();
            }

            $actor = (int) Auth::id();
            $now = now();

            $unrecorded = AuditItem::query()->where('audit_id', $locked->id)->whereNull('result')->count();

            if ($unrecorded > 0 && ! $markRestMissing) {
                throw InvalidAssetState::auditHasUnrecorded($unrecorded);
            }

            if ($unrecorded > 0) {
                AuditItem::query()->where('audit_id', $locked->id)->whereNull('result')->update([
                    'result' => AuditResult::Missing->value,
                    'note' => __('inventory.audits.not_found_at_close'),
                    'checked_by' => $actor,
                    'checked_at' => $now,
                ]);
            }

            $outcome = $this->apply($locked, $actor, $now);

            $locked->forceFill(['closed_by' => $actor, 'closed_at' => $now])->save();
            $locked->closeOutcome = ['marked_missing' => $unrecorded, ...$outcome];

            $summary = AuditSummary::of($locked);

            app(ActivityRecorder::class)->record($locked, 'inventory_audit.closed', [], [
                'found' => $summary['found'],
                'missing' => $summary['missing'],
                'damaged' => $summary['damaged'],
                'discrepancies' => $summary['discrepancies'],
                ...$locked->closeOutcome,
            ], false);

            return $locked;
        });
    }

    /**
     * Write the results onto the assets, in ascending asset id.
     *
     * @return array{applied: int, verified: int, skipped: int}
     */
    private function apply(Audit $audit, int $actor, CarbonInterface $now): array
    {
        $applied = $verified = $skipped = 0;
        /** @var User $user */
        $user = Auth::user();
        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.audit');

        $items = AuditItem::query()->where('audit_id', $audit->id)->orderBy('asset_id')->get(['asset_id', 'result', 'note']);

        foreach ($items->chunk(self::LockChunk) as $chunk) {
            $assets = Asset::query()->whereIn('id', $chunk->pluck('asset_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $verifiedIds = [];
            $inTransit = Asset::query()->whereIn('id', $chunk->pluck('asset_id'))->whereHas('inTransitItem')->pluck('id')->flip();

            foreach ($chunk as $item) {
                $asset = $assets->get($item->asset_id);

                // Gone, outside the cities the closer may audit, or on its way to another city: left alone.
                if ($asset === null
                    || ($cityIds !== null && ! in_array((int) $asset->city_id, $cityIds, true))
                    || $inTransit->has($asset->id)) {
                    $skipped++;

                    continue;
                }

                if ($item->result === AuditResult::Found) {
                    if ($asset->status->isTerminal()) {
                        $skipped++;
                    } else {
                        $verifiedIds[] = $asset->id;
                    }

                    continue;
                }

                $target = $item->result === AuditResult::Damaged ? AssetStatus::Broken : AssetStatus::Missing;

                if ($asset->status === $target) {
                    continue;
                }

                if (! ReportAssetCondition::isAllowed($asset->status, $target)) {
                    $skipped++;

                    continue;
                }

                $note = trim((string) $item->note);
                $event = $target === AssetStatus::Broken ? 'inventory_asset.audit_damaged' : 'inventory_asset.audit_missing';

                $asset->fill(['status' => $target])->saveAsActivity($event, ['audit_id' => $audit->id] + ($note === '' ? [] : ['note' => $note]));
                $applied++;
            }

            if ($verifiedIds !== []) {
                Asset::query()->whereIn('id', $verifiedIds)->update(['last_verified_at' => $now, 'last_verified_by' => $actor]);
                $verified += count($verifiedIds);
            }
        }

        return ['applied' => $applied, 'verified' => $verified, 'skipped' => $skipped];
    }
}
