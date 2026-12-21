<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use App\Support\Access\AccessScope;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;

/**
 * "The user's cities" for an inventory permission: the one definition that
 * Asset::visibleTo() and AssetPolicy both read (contracts §3, §4).
 *
 * A permission held by role (the usual can()) counts in the city of the
 * user's own employee record; `inventory.view-all` lifts that limit to every
 * city; an access grant on a city adds that city (AccessScope, off unless
 * `access-control.access_grants.enabled`). Bound scoped: the employee's city
 * is read once per user and request.
 */
final class AssetAccess
{
    /** @var array<int, int|null> */
    private array $employeeCities = [];

    public function __construct(private readonly AccessScope $scope) {}

    /**
     * The cities the user holds $permission in; null means every city.
     *
     * @return list<int>|null
     */
    public function cityIds(User $user, string $permission): ?array
    {
        $heldByRole = $user->can($permission);

        if ($heldByRole && $user->can('inventory.view-all')) {
            return null;
        }

        $ids = $this->scope->scopeIds($user, $permission, 'city');

        if ($heldByRole && ($cityId = $this->employeeCityId($user)) !== null) {
            $ids[] = $cityId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether the user holds $permission in one city.
     */
    public function allows(User $user, string $permission, ?int $cityId): bool
    {
        $cityIds = $this->cityIds($user, $permission);

        if ($cityIds === null) {
            return true;
        }

        return $cityId !== null && in_array($cityId, $cityIds, true);
    }

    /**
     * Whether the user holds $permission anywhere: by role, or through a
     * grant on at least one city.
     */
    public function allowsSomewhere(User $user, string $permission): bool
    {
        return $user->can($permission) || $this->scope->scopeIds($user, $permission, 'city') !== [];
    }

    /**
     * The city of the user's own employee record, if any.
     */
    public function employeeCityId(User $user): ?int
    {
        $employeeId = $user->employee_id;

        if ($employeeId === null) {
            return null;
        }

        $userId = (int) $user->getKey();

        if (! array_key_exists($userId, $this->employeeCities)) {
            $cityId = Employee::query()->whereKey($employeeId)->value('city_id');
            $this->employeeCities[$userId] = $cityId === null ? null : (int) $cityId;
        }

        return $this->employeeCities[$userId];
    }
}
