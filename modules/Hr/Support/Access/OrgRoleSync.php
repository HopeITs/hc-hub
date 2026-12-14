<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Access;

use App\Models\Role;
use App\Support\Access\RoleAliases;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\UserRoleSuspension;
use Modules\Hr\Support\Journeys\Notifications\JourneyNotice;
use Throwable;

/**
 * Keeps the HR roles that follow from the org chart and the contracts in step with them
 * (HR decision 2026-11-24):
 *
 *  - every user of an active employee holds the HR `employee` role;
 *  - the HR `manager` role is held exactly by whoever holds, on a running contract, a position
 *    that a staffed position reports to (direct_manager_id). A general manager (either the HR
 *    or the Tracking name) is not given it: that role already covers everyone;
 *  - an HR raised role (config('access-control.suspend_without_contract')) is stood down while
 *    its holder has no running contract, kept in user_role_suspensions, and given back when a
 *    contract runs again. HR Syria is told either way.
 *
 * Users and roles are shared with Tracking, so this only ever adds, removes or suspends the HR
 * role names above. A Tracking role ('Super Admin', 'General Manager', 'Managers', 'Team Member',
 * 'MEAL'...) is never added, removed or suspended, and the active (display) role is only moved
 * when it pointed at a role this sync just took away.
 *
 * A user without an employee record, or whose employee is inactive, is left alone.
 */
class OrgRoleSync
{
    public const EMPLOYEE_ROLE = 'employee';

    public const MANAGER_ROLE = 'manager';

    /** @var array<string, int>|null */
    private ?array $roleIds = null;

    public function __construct(private readonly RoleAliases $aliases) {}

    /**
     * @return array{added: list<string>, removed: list<string>, suspended: list<string>, restored: list<string>, inherited: list<string>}
     */
    public function syncUser(User $user, bool $notify = true): array
    {
        $changes = ['added' => [], 'removed' => [], 'suspended' => [], 'restored' => [], 'inherited' => []];
        $employee = $user->employee_id === null ? null : $user->employee;

        if ($employee === null || ! $employee->is_active) {
            return $changes;
        }

        $before = $this->roleNames($user);

        DB::transaction(function () use ($user, $before, &$changes): void {
            $running = $this->runningPositionIds((int) $user->employee_id);

            if (! in_array(self::EMPLOYEE_ROLE, $before, true) && $this->roleId(self::EMPLOYEE_ROLE) !== null) {
                $user->assignRole(self::EMPLOYEE_ROLE);
                $changes['added'][] = self::EMPLOYEE_ROLE;
            }

            $shouldManage = $running !== []
                && ! $this->holdsGeneralManager($before)
                && $this->leadsAStaffedPosition($running);

            if ($shouldManage && ! in_array(self::MANAGER_ROLE, $before, true) && $this->roleId(self::MANAGER_ROLE) !== null) {
                $user->assignRole(self::MANAGER_ROLE);
                $changes['added'][] = self::MANAGER_ROLE;
            } elseif (! $shouldManage && in_array(self::MANAGER_ROLE, $before, true)) {
                $user->removeRole(self::MANAGER_ROLE);
                $changes['removed'][] = self::MANAGER_ROLE;
            }

            if ($running === []) {
                foreach ($before as $name) {
                    if (! $this->isSuspendable($name) || $this->roleId($name) === null) {
                        continue;
                    }

                    UserRoleSuspension::query()->firstOrCreate(
                        ['user_id' => $user->id, 'role_id' => $this->roleId($name)],
                        ['reason' => UserRoleSuspension::REASON_NO_CONTRACT, 'suspended_at' => now()],
                    );
                    $user->removeRole($name);
                    $changes['suspended'][] = $name;
                }

                return;
            }

            UserRoleSuspension::query()->with('role')->where('user_id', $user->id)->get()
                ->each(function (UserRoleSuspension $suspension) use ($user, &$changes): void {
                    $role = $suspension->role;

                    if ($role !== null && ! $user->roles()->whereKey($role->id)->exists()) {
                        $user->assignRole($role);
                        $changes['restored'][] = $role->name;
                    }

                    $suspension->delete();
                });

            // The raised roles of whoever held these positions before (SeatSuccession).
            $changes['inherited'] = app(SeatSuccession::class)->inheritRoles($user);
        });

        $user->unsetRelation('roles');

        if ($changes['removed'] !== [] || $changes['suspended'] !== []) {
            $this->repairActiveRole($user);
        }

        $user->recordRoleChange($before, $this->roleNames($user));

        if ($notify && ($changes['suspended'] !== [] || $changes['restored'] !== [] || $changes['inherited'] !== [])) {
            $this->notifyHrSyria($user, $changes['suspended'], $changes['restored'], $changes['inherited']);
        }

        return $changes;
    }

    /**
     * @return array{added: int, removed: int, suspended: int, restored: int, inherited: int} how many users had each kind of change
     */
    public function syncAll(): array
    {
        $totals = ['added' => 0, 'removed' => 0, 'suspended' => 0, 'restored' => 0, 'inherited' => 0];

        User::query()
            ->whereNotNull('employee_id')
            ->whereHas('employee', fn (Builder $query) => $query->where('is_active', true))
            ->with('employee')
            ->chunkById(200, function (Collection $users) use (&$totals): void {
                foreach ($users as $user) {
                    foreach ($this->syncUser($user) as $kind => $roles) {
                        $totals[$kind] += $roles === [] ? 0 : 1;
                    }
                }
            });

        return $totals;
    }

    /**
     * Positions this employee holds on a running, non-draft contract.
     *
     * @return list<int>
     */
    private function runningPositionIds(int $employeeId): array
    {
        return array_values(Contract::query()
            ->activeNow()
            ->where('employee_id', $employeeId)
            ->where('type', '!=', ContractType::Draft->value)
            ->whereNotNull('position_id')
            ->pluck('position_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all());
    }

    /**
     * @return list<string>
     */
    private function roleNames(User $user): array
    {
        return array_values($user->roles()->pluck('roles.name')->map(fn (mixed $name): string => (string) $name)->all());
    }

    /**
     * @param  list<int>  $positionIds
     */
    private function leadsAStaffedPosition(array $positionIds): bool
    {
        return Position::query()
            ->where('is_active', true)
            ->whereIn('direct_manager_id', $positionIds)
            ->whereNotIn('id', $positionIds)
            ->whereHas('contracts', fn (Builder $query) => $query->activeNow()->where('type', '!=', ContractType::Draft->value))
            ->exists();
    }

    /**
     * Either name of the general manager (HR's or Tracking's) already covers everyone.
     *
     * @param  list<string>  $held
     */
    private function holdsGeneralManager(array $held): bool
    {
        $names = $this->aliases->roleNames('general-manager');

        foreach ($held as $name) {
            if (in_array(strtoupper(trim($name)), $names, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only the HR role names listed in config; matched exactly, so 'Super Admin' or
     * 'General Manager' (Tracking) never match 'super-admin' or 'general-manager'.
     */
    private function isSuspendable(string $roleName): bool
    {
        foreach ((array) config('access-control.suspend_without_contract', []) as $entry) {
            if ($entry === $roleName || ($entry === 'HR-*' && Str::startsWith($roleName, 'HR-'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The active role is display only, so it moves only when it pointed at a role just taken
     * away: to the HR employee role if held, else the user's oldest remaining role, else none.
     */
    private function repairActiveRole(User $user): void
    {
        if ($user->active_role_id === null || $user->roles()->whereKey($user->active_role_id)->exists()) {
            return;
        }

        $remaining = $user->roles()->orderBy('roles.id')->get(['roles.id', 'roles.name']);
        $next = $remaining->firstWhere('name', self::EMPLOYEE_ROLE) ?? $remaining->first();

        $user->forceFill(['active_role_id' => $next?->getKey()])->save();
    }

    /**
     * @param  list<string>  $suspended
     * @param  list<string>  $restored
     * @param  list<string>  $inherited
     */
    private function notifyHrSyria(User $user, array $suspended, array $restored, array $inherited = []): void
    {
        $employee = $user->employee;
        $recipients = User::query()
            ->whereKeyNot($user->id)
            ->whereHas('roles', fn (Builder $query) => $query->where('name', 'HR-SYR'))
            ->whereHas('employee', fn (Builder $query) => $query->where('is_active', true))
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        $url = filled($employee->username) ? route('hr.employees.show', ['employee' => $employee->username]) : route('dashboard');
        $name = ['en' => $employee->nameForLocale('en'), 'ar' => $employee->nameForLocale('ar')];
        $notices = array_filter([
            'roles-suspended' => $suspended,
            'roles-restored' => $restored,
            'roles-inherited' => $inherited,
        ]);

        foreach ($notices as $kind => $roles) {
            $notice = new JourneyNotice($kind, ['name' => $name, 'roles' => implode(', ', $roles)], $url);

            foreach ($recipients as $recipient) {
                try {
                    $recipient->notify($notice);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }
    }

    private function roleId(string $name): ?int
    {
        $this->roleIds ??= Role::query()->where('guard_name', 'web')->pluck('id', 'name')->map(fn (mixed $id): int => (int) $id)->all();

        return $this->roleIds[$name] ?? null;
    }
}
