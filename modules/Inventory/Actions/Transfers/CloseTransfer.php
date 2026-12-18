<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;

/**
 * The destination closes a transfer in transit (contracts §5; the contract
 * signature has no note, the prompt requires one): every item not received
 * becomes Missing and stays in the source city, the transfer becomes
 * Received with `received_by` / `received_at`, and the note is appended to
 * `notes`. The status change is checked with ReportAssetCondition::isAllowed()
 * but not routed through its handle(): that Action's gate needs `report` in
 * the asset's city, which a destination user may lack. An asset that cannot
 * become Missing (already missing, or sold) is left as it is.
 */
final class CloseTransfer
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer, string $note): Transfer
    {
        Gate::authorize('close', $transfer);

        $note = trim($note);

        if ($note === '') {
            throw InvalidAssetState::transferCloseNoteRequired();
        }

        /** @var User $actor */
        $actor = Auth::user();

        return DB::transaction(function () use ($transfer, $note, $actor): Transfer {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! $locked->isInTransit()) {
                throw InvalidAssetState::transferNotInTransit();
            }

            $ids = $locked->items()->waiting()->orderBy('asset_id')->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();
            $assets = $ids === [] ? collect() : Asset::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($assets as $asset) {
                if (ReportAssetCondition::isAllowed($asset->status, AssetStatus::Missing)) {
                    $asset->fill(['status' => AssetStatus::Missing])
                        ->saveAsActivity('inventory_asset.missing_in_transfer', ['transfer' => $locked->reference, 'name' => $locked->reference, 'note' => $note]);
                }
            }

            $locked->forceFill([
                'status' => TransferStatus::Received,
                'received_by' => $actor->id,
                'received_at' => now(),
                'notes' => $locked->notes === null || $locked->notes === '' ? $note : $locked->notes."\n".$note,
            ])->save();

            $locked->logActivity('inventory_transfer.closed', ['note' => $note]);

            return $locked;
        });
    }
}
