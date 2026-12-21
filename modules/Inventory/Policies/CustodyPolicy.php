<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may act on a custody (contracts §4, D9). Handing over and taking back
 * are abilities of the asset (AssetPolicy::assign / return).
 */
class CustodyPolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    /**
     * Confirm receipt: an employee custody only by the holding employee's own
     * user; a center or department custody by a user with `inventory.assign`
     * in the asset's city.
     */
    public function acknowledge(User $user, Custody $custody): bool
    {
        if ($custody->holder_type === HolderType::Employee) {
            return $user->employee_id !== null && $custody->employee_id === (int) $user->employee_id;
        }

        $cityId = Asset::query()->withTrashed()->whereKey($custody->asset_id)->value('city_id');

        return $this->access->allows($user, 'inventory.assign', $cityId === null ? null : (int) $cityId);
    }
}
