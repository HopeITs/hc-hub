<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Recipients;

use App\Models\AccessGrant;
use App\Models\Activity;
use App\Models\Permission;
use App\Notifications\Recipients\ModuleRecipients;
use App\Support\Access\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Support\AssetAccess;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * The recipient map of the `inventory` notification module (contracts §8).
 *
 * Four events fan out; the Actions log every other entry without notifying.
 * `inventory_asset.assigned` of an employee custody reaches the holding
 * employee at Important priority (the actor is told when that employee has no
 * login). `inventory_transfer.sent` reaches the users who hold
 * `inventory.transfer` in the destination city (directUserIds()). The
 * asset's program manager is not told. A recipient whose only inventory right
 * is `inventory.view-own` still passes RecipientFilter: the module's view
 * permissions are the three inventory view rights. The filter also removes
 * the actor.
 *
 * Disposals (I13): `inventory_disposal.requested` goes to the approvers of
 * the asset's city (the requester is dropped by the actor filter),
 * `inventory_disposal.decided` to the requester only.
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
     * The users named on the record: a sent transfer's destination-city
     * transfer users, a disposal request's approvers, or a decided
     * disposal's requester.
     *
     * @return list<int>
     */
    public function directUserIds(Activity $activity): array
    {
        return match (true) {
            $activity->event === 'inventory_transfer.sent' => $this->transferUserIdsIn((int) ($activity->properties['to_city_id'] ?? 0)),
            $activity->subject_type === 'inventory_disposal' => $this->disposalUserIds($activity),
            default => [],
        };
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

    /**
     * A new request tells the approvers of the asset's city; a decision tells
     * the person who asked. Nothing else about a disposal notifies.
     *
     * @return list<int>
     */
    private function disposalUserIds(Activity $activity): array
    {
        return match ($activity->event) {
            'inventory_disposal.requested' => $this->approverUserIds($activity->properties['city_id'] ?? null),
            'inventory_disposal.decided' => $this->uniqueIds([$activity->properties['requested_by'] ?? null]),
            default => [],
        };
    }

    /**
     * Users holding `inventory.approve-disposal` in a city: by role or
     * directly (AssetAccess decides the city). The permission is held by a
     * few people, so the candidate query stays small.
     *
     * @return list<int>
     */
    private function approverUserIds(mixed $cityId): array
    {
        $permission = 'inventory.approve-disposal';

        if (! is_numeric($cityId) || ! Permission::query()->where('name', $permission)->exists()) {
            return [];
        }

        $access = app(AssetAccess::class);

        return $this->uniqueIds(User::query()
            ->permission($permission)
            ->limit(200)
            ->get()
            ->filter(fn (User $user): bool => $access->allows($user, $permission, (int) $cityId))
            ->map(fn (User $user): int => (int) $user->getKey())
            ->all());
    }
}
