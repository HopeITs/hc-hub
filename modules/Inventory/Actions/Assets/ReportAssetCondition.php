<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Assets;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * Reports an asset broken or missing, or puts it back in service (contracts
 * §5, D7). Allowed: in stock or in use → broken | missing; broken → in stock
 * | missing; missing → in stock (found). A held asset keeps its open custody
 * when reported (the holder stays accountable until it is returned), and
 * putting it back returns it to that holder: `$to = InStock` lands on InUse
 * while a custody is open. Its holder may report a problem (AssetPolicy::report)
 * but putting an asset back needs `assign` in its city. Logs one
 * `inventory_asset.condition_reported` activity, with the note.
 */
final class ReportAssetCondition
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Asset $asset, AssetStatus $to, ?string $note): Asset
    {
        Gate::authorize('report', $asset);

        if ($to === AssetStatus::InStock) {
            Gate::authorize('assign', $asset);
        }

        return DB::transaction(function () use ($asset, $to, $note): Asset {
            $locked = Asset::query()->lockForUpdate()->findOrFail($asset->id);

            if (! self::isAllowed($locked->status, $to)) {
                throw InvalidAssetState::statusChangeNotAllowed($locked->status, $to);
            }

            if ($locked->isInTransit()) {
                throw InvalidAssetState::inTransit();
            }

            $isHeld = Custody::query()->where('asset_id', $locked->id)->open()->lockForUpdate()->exists();
            $attributes = ['status' => $to === AssetStatus::InStock && $isHeld ? AssetStatus::InUse : $to];

            if (! $isHeld) {
                $attributes += ['holder_type' => HolderType::Store, 'employee_id' => null, 'department_id' => null];
            }

            $note = trim((string) $note);

            $locked->fill($attributes)->saveAsActivity('inventory_asset.condition_reported', $note === '' ? [] : ['note' => $note]);

            return $locked;
        });
    }

    /**
     * Whether ReportAssetCondition moves an asset from $from to $to.
     */
    public static function isAllowed(AssetStatus $from, AssetStatus $to): bool
    {
        return match ($from) {
            AssetStatus::InStock, AssetStatus::InUse => in_array($to, [AssetStatus::Broken, AssetStatus::Missing], true),
            AssetStatus::Broken => in_array($to, [AssetStatus::InStock, AssetStatus::Missing], true),
            AssetStatus::Missing => $to === AssetStatus::InStock,
            AssetStatus::Sold, AssetStatus::Disposed => false,
        };
    }
}
