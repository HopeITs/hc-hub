<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Support\Collection;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\TransferItem;

/**
 * The one guard for putting assets on a transfer (contracts §6.3, §6.4):
 * CreateTransfer and AddTransferItems both lock and check through it.
 *
 * Lock order of every transfer Action: the transfer row first (when one
 * exists), then the asset rows in ascending id, never a custody row. The
 * locking read of the asset rows is the first thing that happens inside the
 * transaction, so the plain reads that follow (custody, open transfers) see
 * everything a concurrent Action committed before it released the same rows.
 */
final class TransferAssets
{
    /**
     * Distinct ids, ascending.
     *
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    public function normalise(array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Lock the assets in ascending id; refuse an empty list or an id that
     * is not an asset.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Asset>
     *
     * @throws InvalidAssetState
     */
    public function lock(array $ids): Collection
    {
        if ($ids === []) {
            throw InvalidAssetState::transferNoAssets();
        }

        $assets = Asset::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        if ($assets->count() !== count($ids)) {
            throw InvalidAssetState::transferUnknownAsset();
        }

        return $assets;
    }

    /**
     * Every asset must be in the source city (and center, when one is given),
     * in stock, with no open custody and on no open transfer (a draft or an
     * in-transit one holding it, not yet received). The first offender, by id,
     * is named; nothing is written by this method.
     *
     * @param  Collection<int, Asset>  $assets
     *
     * @throws InvalidAssetState
     */
    public function ensureTransferable(Collection $assets, int $fromCityId, ?int $fromCenterId): void
    {
        $ids = $assets->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        $handedOver = Custody::query()->whereIn('asset_id', $ids)->open()->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();
        $onTransfer = TransferItem::query()
            ->whereIn('asset_id', $ids)
            ->waiting()
            ->whereIn('transfer_id', Transfer::query()->whereIn('status', [TransferStatus::Draft->value, TransferStatus::InTransit->value])->select('id'))
            ->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($assets as $asset) {
            if ($asset->city_id !== $fromCityId || ($fromCenterId !== null && $asset->center_id !== $fromCenterId)) {
                throw InvalidAssetState::transferAssetOutsideSource($asset->asset_tag);
            }

            if ($asset->status !== AssetStatus::InStock) {
                throw InvalidAssetState::transferAssetNotInStock($asset->asset_tag);
            }

            if (in_array($asset->id, $handedOver, true)) {
                throw InvalidAssetState::transferAssetHandedOver($asset->asset_tag);
            }

            if (in_array($asset->id, $onTransfer, true)) {
                throw InvalidAssetState::transferAssetOnTransfer($asset->asset_tag);
            }
        }
    }
}
