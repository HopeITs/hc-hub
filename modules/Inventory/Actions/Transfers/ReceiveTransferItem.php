<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\TransferItem;

/**
 * Confirms one item on arrival (contracts §5, §6.5): the destination side
 * only (TransferPolicy::receive). The asset must be an item of this transfer,
 * which must be in transit. The item gets `received_at`, `received_by` and
 * the note, and the asset moves: `city_id` and `center_id` become the
 * destination's (no center when none), the status stays in stock and the tag
 * is never touched. This is the only Action that writes an existing asset's
 * city or center. Idempotent: an item already received is returned as it is,
 * with no second entry. The last item received completes the transfer.
 *
 * Logs `inventory_asset.transferred` on the asset (one entry, through
 * saveAsActivity) and `inventory_transfer.item_received` on the transfer.
 */
final class ReceiveTransferItem
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer, int $assetId, ?string $note = null): TransferItem
    {
        Gate::authorize('receive', $transfer);

        /** @var User $actor */
        $actor = Auth::user();

        return DB::transaction(function () use ($transfer, $assetId, $note, $actor): TransferItem {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);
            $item = $locked->items()->where('asset_id', $assetId)->first();

            if ($item?->isReceived()) {
                return $item;
            }

            if (! $locked->isInTransit()) {
                throw InvalidAssetState::transferNotInTransit();
            }

            if ($item === null) {
                throw InvalidAssetState::transferItemMissing();
            }

            $asset = Asset::query()->lockForUpdate()->findOrFail($assetId);
            if ($asset->status !== AssetStatus::InStock) {
                throw InvalidAssetState::transferAssetChanged($asset->asset_tag);
            }

            $note = trim((string) $note);

            $item->forceFill([
                'received_at' => now(),
                'received_by' => $actor->id,
                'note' => $note === '' ? null : $note,
            ])->save();

            $asset->fill(['city_id' => $locked->to_city_id, 'center_id' => $locked->to_center_id])
                ->saveAsActivity('inventory_asset.transferred', [
                    'transfer' => $locked->reference,
                    'field' => $asset->isDirty('city_id') ? 'city_id' : 'center_id',
                ]);

            if (! $locked->items()->waiting()->exists()) {
                $locked->forceFill([
                    'status' => TransferStatus::Received,
                    'received_by' => $actor->id,
                    'received_at' => now(),
                ])->save();
            }

            $locked->logActivity('inventory_transfer.item_received', ['name' => $asset->asset_tag]);

            return $item;
        });
    }
}
