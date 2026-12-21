<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may do what to an asset (contracts §4). Every city-scoped ability asks
 * AssetAccess whether the user holds the permission in the asset's city: by
 * role in their own employee's city, everywhere with `inventory.view-all`, or
 * in a city an access grant names.
 */
class AssetPolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $user->can('inventory.view-all') || $this->access->allowsSomewhere($user, 'inventory.view-city');
    }

    public function view(User $user, Asset $asset): bool
    {
        if ($user->can('inventory.view-all') || $this->access->allows($user, 'inventory.view-city', $asset->city_id)) {
            return true;
        }

        return $user->can('inventory.view-own') && $this->isHeldByUser($user, $asset);
    }

    /**
     * With a city: `inventory.manage` there. Without: `inventory.manage`
     * somewhere (the create button before a city is chosen).
     */
    public function create(User $user, ?int $cityId = null): bool
    {
        if ($cityId === null) {
            return $this->access->allowsSomewhere($user, 'inventory.manage');
        }

        return $this->access->allows($user, 'inventory.manage', $cityId);
    }

    public function update(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.manage', $asset->city_id);
    }

    public function assign(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.assign', $asset->city_id);
    }

    public function return(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.assign', $asset->city_id);
    }

    public function transfer(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.transfer', $asset->city_id);
    }

    public function requestDisposal(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.dispose', $asset->city_id);
    }

    /**
     * Report an asset broken or missing: IT in its city, or its holder.
     */
    public function report(User $user, Asset $asset): bool
    {
        return $this->access->allows($user, 'inventory.assign', $asset->city_id) || $this->isHeldByUser($user, $asset);
    }

    private function isHeldByUser(User $user, Asset $asset): bool
    {
        return $user->employee_id !== null
            && $asset->holder_type === HolderType::Employee
            && $asset->employee_id === (int) $user->employee_id;
    }
}
