<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Access;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\UserRoleSuspension;
use Modules\Hr\Support\Checklists\ChecklistWorkflow;
use Modules\Hr\Support\Journeys\DeliveryLedger;

/**
 * What belongs to a seat (a position) moves with it when its holder leaves
 * and someone else takes it, with nobody doing it by hand (hc-hr, decided
 * 2026-11-25; ported 2026-12-13):
 *
 *  - the raised roles the last holder had (HR of a city, general manager) are
 *    given to whoever holds the position next, once per contract
 *    (inheritRoles, from OrgRoleSync at sign-in and nightly). An
 *    administrator role never travels: it is granted on purpose;
 *  - work left open by someone who left (items still to hand over or to
 *    take back) goes to whoever now holds their position, and so does their
 *    place in the city's delivery list (handOverOpenWork, nightly);
 *  - until that runs, readers ask current() for the person to show.
 *
 * "Holds" is a running, non-draft contract on the position. "Left" is an
 * inactive employee. When a position has several holders the successor is
 * ambiguous and nothing moves: HR decides.
 */
class SeatSuccession
{
    /** Roles that travel with the seat. Never super-admin. */
    public const array SEAT_ROLES = ['general-manager', 'HR-*'];

    public const string LEDGER_KIND = 'seat-roles';

    /**
     * The person to use in place of $named: themself while active, else the
     * one person who now holds the position they last held. Null when nobody
     * (or more than one person) does.
     */
    public function current(?Employee $named): ?Employee
    {
        if ($named === null || $named->is_active) {
            return $named;
        }

        return $this->successorOf($named);
    }

    /** The one active holder of the position $employee last held, if exactly one. */
    public function successorOf(Employee $employee): ?Employee
    {
        $positionId = Contract::query()
            ->where('employee_id', $employee->id)
            ->where('type', '!=', ContractType::Draft->value)
            ->orderByDesc('end_date')
            ->orderByDesc('id')
            ->value('position_id');

        if ($positionId === null) {
            return null;
        }

        $holders = Employee::query()
            ->where('is_active', true)
            ->whereKeyNot($employee->id)
            ->whereHas('contracts', fn ($contract) => $contract
                ->activeNow()
                ->where('type', '!=', ContractType::Draft->value)
                ->where('position_id', $positionId))
            ->with('account')
            ->limit(2)
            ->get();

        return $holders->count() === 1 ? $holders->first() : null;
    }

    /**
     * Give $user the seat roles the previous holder of each position they now
     * hold had. Once per contract: a role HR later takes away by hand is not
     * given back.
     *
     * @return list<string> the roles given
     */
    public function inheritRoles(User $user): array
    {
        if ($user->employee_id === null) {
            return [];
        }

        $given = [];
        $ledger = app(DeliveryLedger::class);

        $contracts = Contract::query()
            ->activeNow()
            ->where('employee_id', $user->employee_id)
            ->where('type', '!=', ContractType::Draft->value)
            ->get(['id', 'position_id', 'start_date']);

        foreach ($contracts as $contract) {
            $predecessor = $this->predecessorOn((int) $contract->position_id, (int) $user->employee_id);
            $roles = $predecessor !== null ? $this->seatRolesOf($predecessor) : [];
            $missing = array_values(array_filter($roles, fn (string $role): bool => ! $user->hasRole($role)));

            if ($missing === [] || $ledger->claim(self::LEDGER_KIND, (int) $user->id, [(int) $contract->id], $contract->start_date) === []) {
                continue;
            }

            foreach ($missing as $role) {
                $user->assignRole($role);
                $given[] = $role;
            }

            Log::info('hr.access.roles_inherited_with_position', [
                'user_id' => $user->id,
                'roles' => $missing,
                'position_id' => (int) $contract->position_id,
                'contract_id' => (int) $contract->id,
                'from_employee_id' => $predecessor?->id,
            ]);
        }

        return array_values(array_unique($given));
    }

    /**
     * Move what people who left still hold to whoever holds their position now:
     * items they were to hand over or take back, and their place in the
     * city's delivery list.
     *
     * @return array{deliveries: int, returns: int, defaults: int}
     */
    public function handOverOpenWork(): array
    {
        $moved = ['deliveries' => 0, 'returns' => 0, 'defaults' => 0];
        $workflow = app(ChecklistWorkflow::class);
        $successors = [];
        $successor = function (int $employeeId) use (&$successors): ?Employee {
            if (! array_key_exists($employeeId, $successors)) {
                $employee = Employee::query()->find($employeeId);
                $successors[$employeeId] = $employee !== null && ! $employee->is_active ? $this->successorOf($employee) : null;
            }

            return $successors[$employeeId];
        };

        Checklist::query()
            ->where('delivered_status', ChecklistWorkflow::PENDING)
            ->whereHas('delivered', fn ($employee) => $employee->where('is_active', false))
            ->with('employee')
            ->each(function (Checklist $row) use ($workflow, $successor, &$moved): void {
                $to = $successor((int) $row->delivered_id);

                if ($to !== null && $row->employee !== null && $workflow->assignForDelivery($row->employee, (int) $row->item_id, $to) !== null) {
                    $moved['deliveries']++;
                }
            });

        Checklist::query()
            ->where('returned_status', ChecklistWorkflow::PENDING)
            ->whereHas('receiver', fn ($employee) => $employee->where('is_active', false))
            ->each(function (Checklist $row) use ($workflow, $successor, &$moved): void {
                $to = $successor((int) $row->receiver_id);

                if ($to !== null && $workflow->reassignReturn((int) $row->id, $to) !== null) {
                    $moved['returns']++;
                }
            });

        DefaultDeliverable::query()
            ->whereHas('employee', fn ($employee) => $employee->where('is_active', false))
            ->each(function (DefaultDeliverable $row) use ($successor, &$moved): void {
                $to = $successor((int) $row->employee_id);

                if ($to === null) {
                    return;
                }

                $from = (int) $row->employee_id;
                $row->update(['employee_id' => $to->id]);
                Log::info('hr.checklist.default_deliverer_succeeded', ['from' => $from, 'to' => $to->id, 'item_id' => (int) $row->item_id, 'city_id' => (int) $row->city_id]);
                $moved['defaults']++;
            });

        return $moved;
    }

    /**
     * The last person to hold $positionId before $newcomerId, once they no
     * longer hold it (now or later).
     */
    private function predecessorOn(int $positionId, int $newcomerId): ?Employee
    {
        $last = Contract::query()
            ->where('position_id', $positionId)
            ->where('employee_id', '!=', $newcomerId)
            ->where('type', '!=', ContractType::Draft->value)
            ->orderByDesc('end_date')
            ->orderByDesc('id')
            ->first(['id', 'employee_id']);

        if ($last === null) {
            return null;
        }

        $stillHolds = Contract::query()
            ->where('position_id', $positionId)
            ->where('employee_id', $last->employee_id)
            ->where('type', '!=', ContractType::Draft->value)
            ->where('is_active', true)
            ->whereDate('end_date', '>=', now())
            ->exists();

        return $stillHolds ? null : Employee::query()->with('account')->find($last->employee_id);
    }

    /** @return list<string> the seat roles the person holds or had suspended */
    private function seatRolesOf(Employee $employee): array
    {
        $user = $employee->account;

        if ($user === null) {
            return [];
        }

        return $user->roles()->pluck('roles.name')
            ->merge(UserRoleSuspension::query()->where('user_id', $user->id)->with('role')->get()->pluck('role.name'))
            ->filter()
            ->unique()
            ->filter(fn (string $name): bool => $this->travels($name))
            ->values()
            ->all();
    }

    private function travels(string $role): bool
    {
        foreach (self::SEAT_ROLES as $entry) {
            if ($entry === $role || ($entry === 'HR-*' && Str::startsWith($role, 'HR-'))) {
                return true;
            }
        }

        return false;
    }
}
