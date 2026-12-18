<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Recipients;

use App\Models\AccessGrant;
use App\Models\Activity;
use App\Notifications\Recipients\ModuleRecipients;
use App\Support\Access\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\HolderType;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * The recipient map of the `inventory` notification module (contracts §8).
 *
 * Two events fan out; the Actions log every other entry without notifying.
 * `inventory_asset.assigned` of an employee custody reaches the holding
 * employee at Important priority (the actor is told when that employee has no
 * login). `inventory_transfer.sent` reaches the users who hold
 * `inventory.transfer` in the destination city (directUserIds()). The
 * asset's program manager is not told. A recipient whose only inventory right
 * is `inventory.view-own` still passes RecipientFilter: the module's view
 * permissions are the three inventory view rights. The filter also removes
 * the actor.
 */
final class InventoryRecipients extends ModuleRecipients
{
    private const string TransferPermission = 'inventory.transfer';

    /**
     * @return list<int>
     */
    public function assignedEmployeeIds(Activity $activity): array
    {
        if ($activity->event !== 'inventory_asset.assigned' || $this->changedTo($activity, 'holder_type') !== HolderType::Employee->value) {
            return [];
        }

        return $this->uniqueIds([$this->changedTo($activity, 'employee_id')]);
    }

    /**
     * @return list<int>
     */
    public function directUserIds(Activity $activity): array
    {
        if ($activity->event !== 'inventory_transfer.sent') {
            return [];
        }

        return $this->transferUserIdsIn((int) ($activity->properties['to_city_id'] ?? 0));
    }

    public function includesProgramManager(Activity $activity): bool
    {
        return false;
    }

    /**
     * The users who hold `inventory.transfer` in a city, read as AssetAccess
     * reads it: by role or direct permission in the city of their own
     * employee, in every city with `inventory.view-all`, or through an
     * active access grant on the city. A fixed number of queries.
     *
     * @return list<int>
     */
    private function transferUserIdsIn(int $cityId): array
    {
        if ($cityId <= 0) {
            return [];
        }

        $ids = [];

        try {
            $holders = User::permission(self::TransferPermission)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
        } catch (PermissionDoesNotExist) {
            $holders = [];
        }

        if ($holders !== []) {
            $ids = User::query()->whereIn('users.id', $holders)
                ->whereIn('users.employee_id', Employee::query()->where('city_id', $cityId)->select('id'))
                ->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();

            try {
                $everywhere = User::permission('inventory.view-all')->whereIn('users.id', $holders)->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all();
            } catch (PermissionDoesNotExist) {
                $everywhere = [];
            }

            $ids = [...$ids, ...$everywhere];
        }

        if (AccessScope::enabled()) {
            $ids = [...$ids, ...$this->grantedUserIdsIn($cityId)];
        }

        return $this->uniqueIds($ids);
    }

    /**
     * Users with an active grant on the city that gives `inventory.transfer`
     * (itself, or through the granted role).
     *
     * @return list<int>
     */
    private function grantedUserIdsIn(int $cityId): array
    {
        $userIds = AccessGrant::query()
            ->activeAt()
            ->where('scope_type', 'city')
            ->where('scope_id', $cityId)
            ->where(fn (Builder $query) => $query
                ->whereHas('permission', fn (Builder $permission) => $permission->where('name', self::TransferPermission))
                ->orWhereHas('role.permissions', fn (Builder $permission) => $permission->where('name', self::TransferPermission)))
            ->pluck('user_id')->all();

        return $this->uniqueIds($userIds);
    }
}
