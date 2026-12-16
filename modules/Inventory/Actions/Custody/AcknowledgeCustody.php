<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Custody;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * The holder confirms receipt of an open custody (contracts §5, D9): the
 * holding employee for an employee custody, a user with `inventory.assign`
 * in the asset's city for a center or department (CustodyPolicy). Logs one
 * `inventory_asset.custody_acknowledged` activity on the asset. A custody
 * already confirmed is returned unchanged with no second entry; a returned
 * one is refused.
 */
final class AcknowledgeCustody
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Custody $custody): Custody
    {
        Gate::authorize('acknowledge', $custody);

        return DB::transaction(function () use ($custody): Custody {
            $asset = Asset::query()->lockForUpdate()->findOrFail($custody->asset_id);
            $locked = Custody::query()->whereKey($custody->id)->where('asset_id', $asset->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw InvalidAssetState::custodyClosed();
            }

            if ($locked->isAcknowledged()) {
                return $locked;
            }

            $locked->forceFill([
                'acknowledged_at' => now(),
                'acknowledged_by' => (int) Auth::id(),
            ])->save();

            $asset->saveAsActivity('inventory_asset.custody_acknowledged', ['custody_id' => $locked->id]);

            $locked->setRelation('asset', $asset);

            return $locked;
        });
    }
}
