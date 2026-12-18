<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;

/**
 * Takes one asset off a draft (an addition to contracts §5, developer
 * decision): source side only. An asset that is not on the transfer is
 * refused. The asset itself is not touched, so only the transfer row is
 * locked.
 */
final class RemoveTransferItem
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer, int $assetId): Transfer
    {
        Gate::authorize('update', $transfer);

        return DB::transaction(function () use ($transfer, $assetId): Transfer {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! $locked->isDraft()) {
                throw InvalidAssetState::transferNotDraft();
            }

            $item = $locked->items()->where('asset_id', $assetId)->first();

            if ($item === null) {
                throw InvalidAssetState::transferItemMissing();
            }

            $item->delete();
            $locked->logActivity('inventory_transfer.item_removed', ['name' => (string) Asset::withTrashed()->whereKey($assetId)->value('asset_tag')]);

            return $locked;
        });
    }
}
