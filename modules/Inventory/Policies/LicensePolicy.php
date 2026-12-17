<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Models\License;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may do what to a software licence (contracts §4, I16). One permission,
 * `inventory.licenses.manage`, held in the licence's city as for assets
 * (AssetAccess): by role in the user's own employee's city, everywhere with
 * `inventory.view-all`, or in a city an access grant names. A licence with no
 * city is for a user scoped to every city only. `viewKey` is the one ability
 * that lets the secret leave the database; it is the same right as `update`.
 */
class LicensePolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.licenses.manage');
    }

    public function view(User $user, License $license): bool
    {
        return $this->access->allows($user, 'inventory.licenses.manage', $license->city_id);
    }

    /**
     * With a city: `inventory.licenses.manage` there. Without: somewhere (the
     * create button before a city is chosen).
     */
    public function create(User $user, ?int $cityId = null): bool
    {
        if ($cityId === null) {
            return $this->access->allowsSomewhere($user, 'inventory.licenses.manage');
        }

        return $this->access->allows($user, 'inventory.licenses.manage', $cityId);
    }

    public function update(User $user, License $license): bool
    {
        return $this->access->allows($user, 'inventory.licenses.manage', $license->city_id);
    }

    /**
     * Read the licence key itself: the same right as editing the licence.
     */
    public function viewKey(User $user, License $license): bool
    {
        return $this->access->allows($user, 'inventory.licenses.manage', $license->city_id);
    }
}
