<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use App\Models\AccessGrant;
use App\Support\Access\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * The users who hold an inventory permission in one city (or in any city), read
 * as AssetAccess reads it: by role or direct permission in the city of their
 * own employee, in every city with `inventory.view-all`, or through an active
 * access grant on the city. A fixed number of queries whatever the number of
 * users; the recipient map and the alert scanners both use it.
 */
final class PermissionHolders
{
    /**
     * @return list<int>
     */
    public function inCity(string $permission, int $cityId): array
    {
        if ($cityId <= 0) {
            return [];
        }

        $ids = [];
        $holders = $this->holders($permission);

        if ($holders !== []) {
            $ids = User::query()->whereIn('users.id', $holders)
                ->whereIn('users.employee_id', Employee::query()->where('city_id', $cityId)->select('id'))
                ->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();

            $ids = [...$ids, ...$this->viewingEverywhere($holders)];
        }

        if (AccessScope::enabled()) {
            $ids = [...$ids, ...$this->grantedUserIds($permission, $cityId)];
        }

        return $this->unique($ids);
    }

    /**
     * Everyone who holds the permission in at least one city: for a record that
     * belongs to no city.
     *
     * @return list<int>
     */
    public function anywhere(string $permission): array
    {
        $ids = $this->holders($permission);

        if (AccessScope::enabled()) {
            $ids = [...$ids, ...$this->grantedUserIds($permission, null)];
        }

        return $this->unique($ids);
    }

    /**
     * Users who hold the permission by role or directly.
     *
     * @return list<int>
     */
    private function holders(string $permission): array
    {
        try {
            return array_values(User::permission($permission)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all());
        } catch (PermissionDoesNotExist) {
            return [];
        }
    }

    /**
     * Of the holders, those who also have `inventory.view-all`: their right
     * covers every city.
     *
     * @param  list<int>  $holders
     * @return list<int>
     */
    private function viewingEverywhere(array $holders): array
    {
        try {
            return array_values(User::permission('inventory.view-all')->whereIn('users.id', $holders)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all());
        } catch (PermissionDoesNotExist) {
            return [];
        }
    }

    /**
     * Users with an active grant that gives the permission (itself, or through
     * the granted role), on one city or on any.
     *
     * @return list<int>
     */
    private function grantedUserIds(string $permission, ?int $cityId): array
    {
        return array_values(array_map(intval(...), AccessGrant::query()
            ->activeAt()
            ->where('scope_type', 'city')
            ->when($cityId !== null, fn (Builder $query) => $query->where('scope_id', $cityId))
            ->where(fn (Builder $query) => $query
                ->whereHas('permission', fn (Builder $found) => $found->where('name', $permission))
                ->orWhereHas('role.permissions', fn (Builder $found) => $found->where('name', $permission)))
            ->pluck('user_id')->all()));
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function unique(array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), array_filter($ids, is_numeric(...)))));
        sort($ids);

        return $ids;
    }
}
