<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may do what to a SIM line and the plan catalogue (contracts §4, I15).
 * One permission, `inventory.sims.manage`, held in the line's city as for
 * assets (AssetAccess): by role in the user's own employee's city,
 * everywhere with `inventory.view-all`, or in a city an access grant names.
 * There is no SimPlanPolicy: plans are a shared catalogue edited only through
 * managePlans.
 */
class SimLinePolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.sims.manage');
    }

    public function view(User $user, SimLine $line): bool
    {
        return $this->access->allows($user, 'inventory.sims.manage', $line->city_id);
    }

    /**
     * With a city: `inventory.sims.manage` there. Without: somewhere (the
     * create button before a city is chosen).
     */
    public function create(User $user, ?int $cityId = null): bool
    {
        if ($cityId === null) {
            return $this->access->allowsSomewhere($user, 'inventory.sims.manage');
        }

        return $this->access->allows($user, 'inventory.sims.manage', $cityId);
    }

    public function update(User $user, SimLine $line): bool
    {
        return $this->access->allows($user, 'inventory.sims.manage', $line->city_id);
    }

    /**
     * Add, edit and retire plans: the catalogue is shared by every city.
     */
    public function managePlans(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.sims.manage');
    }
}
