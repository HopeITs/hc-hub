<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may take stock (contracts §4): `inventory.audit` in the audit's city,
 * through AssetAccess (by role in the user's own city, everywhere with
 * `inventory.view-all`, or in a city an access grant names). The audit's
 * items follow it: there is no per-item ability.
 */
class AuditPolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    /**
     * The audits list: `inventory.audit` somewhere (it shows only their cities).
     */
    public function viewAny(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.audit');
    }

    public function view(User $user, Audit $audit): bool
    {
        return $this->access->allows($user, 'inventory.audit', $audit->city_id);
    }

    /**
     * Start an audit of a city.
     */
    public function start(User $user, int $cityId): bool
    {
        return $this->access->allows($user, 'inventory.audit', $cityId);
    }

    /**
     * Record a result, or add an asset found off the list.
     */
    public function record(User $user, Audit $audit): bool
    {
        return $this->access->allows($user, 'inventory.audit', $audit->city_id);
    }

    public function close(User $user, Audit $audit): bool
    {
        return $this->access->allows($user, 'inventory.audit', $audit->city_id);
    }
}
