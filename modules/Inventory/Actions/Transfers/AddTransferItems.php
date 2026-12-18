<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\TransferAssets;

/**
 * Adds assets to a draft (an addition to contracts §5, developer decision):
 * source side only, under exactly the create rules (TransferAssets). An asset
 * already on this draft is skipped; one refused asset rejects the whole
 * batch. Adding nothing new writes and logs nothing.
 */
final class AddTransferItems
{
    public function __construct(private readonly TransferAssets $assets) {}

    /**
     * @param  array<int, mixed>  $assetIds
     *
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer, array $assetIds): Transfer
    {
        Gate::authorize('update', $transfer);

        $ids = $this->assets->normalise($assetIds);

        return DB::transaction(function () use ($transfer, $ids): Transfer {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! $locked->isDraft()) {
                throw InvalidAssetState::transferNotDraft();
            }

            $assets = $this->assets->lock($ids);
            $present = $locked->items()->whereIn('asset_id', $ids)->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();
            $new = $assets->reject(fn (Asset $asset): bool => in_array($asset->id, $present, true));

            if ($new->isEmpty()) {
                return $locked;
            }

            $this->assets->ensureTransferable($new, $locked->from_city_id, $locked->from_center_id);

            $locked->items()->createMany($new->map(fn ($asset): array => ['asset_id' => $asset->id])->values()->all());
            $locked->logActivity('inventory_transfer.items_added', ['name' => $new->pluck('asset_tag')->implode(', ')]);

            return $locked;
        });
    }
}
