<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Checklists;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Employee;

/**
 * Who hands checklist items out. The service departments (IT, Communication,
 * HR) deliver equipment and take it back; the same rule decides whose
 * finished hand-overs the "Done requests" page lists.
 */
final class ChecklistPeople
{
    /** The columns Employee::name needs. */
    public const array NAME_COLUMNS = ['id', 'first_name_en', 'first_name_ar', 'last_name_en', 'last_name_ar'];

    /** Department names whose staff see their department's finished hand-overs. */
    public const array SERVICE_DEPARTMENT_NAMES = ['IT', 'Communication', 'HR'];

    /**
     * Department codes whose staff hand items over and take them back (the
     * default deliverers page, the checklist tab, the hand-over page).
     * Communication's code is "CT" (it was "Comm" until
     * 2026_12_02_000102_rename_communication_department_code).
     */
    public const array SERVICE_DEPARTMENT_CODES = ['IT', 'CT', 'HR'];

    /**
     * Employees with an active contract in a service department.
     *
     * @param  list<string>  $values
     * @return Builder<Employee>
     */
    public static function inServiceDepartments(string $column = 'code', array $values = self::SERVICE_DEPARTMENT_CODES): Builder
    {
        return Employee::query()->whereHas(
            'contracts.position.department',
            fn (Builder $department) => $department->whereIn($column, $values),
        );
    }

    /**
     * Who may be a governorate's default deliverer: service-department staff
     * living in it. The picker lists these and SaveDefaultDeliverable accepts only these.
     *
     * @return Builder<Employee>
     */
    public static function defaultDeliverersIn(int $cityId): Builder
    {
        return self::inServiceDepartments()->where('city_id', $cityId);
    }

    /**
     * The people offered as deliverer or receiver on an employee's checklist:
     * the default deliverers of their governorate, every active member of a
     * service department in it (so HR can pick a colleague of the one on the
     * list), whoever is already named on their items, and the person filling
     * the list.
     *
     * @return Collection<int, Employee>
     */
    public static function deliverers(Employee $employee, ?int $actorEmployeeId = null): Collection
    {
        $named = DefaultDeliverable::query()->where('city_id', $employee->city_id)->select('employee_id');

        $team = Employee::query()
            ->where('is_active', true)
            ->where('city_id', $employee->city_id)
            ->whereKeyNot($employee->id)
            ->whereHas('contracts', fn (Builder $contract) => $contract
                ->activeNow()
                ->whereHas('position.department', fn (Builder $department) => $department->whereIn('code', self::SERVICE_DEPARTMENT_CODES)))
            ->select('id');

        $deliverers = Checklist::query()->where('employee_id', $employee->id)->whereNotNull('delivered_id')->select('delivered_id');
        $receivers = Checklist::query()->where('employee_id', $employee->id)->whereNotNull('receiver_id')->select('receiver_id');

        return Employee::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $named)
                ->orWhereIn('id', $team)
                ->orWhereIn('id', $deliverers)
                ->orWhereIn('id', $receivers)
                ->when($actorEmployeeId !== null, fn (Builder $query) => $query->orWhereKey($actorEmployeeId)))
            ->orderBy(Employee::translatedColumn('first_name'))
            ->get(self::NAME_COLUMNS);
    }

    /**
     * The service department the user works in (by active contract), with
     * the ids of everyone in it; null when they are in none.
     *
     * @return array{department: string, employeeIds: list<int>}|null
     */
    public static function departmentContext(User $user): ?array
    {
        if ($user->employee_id === null) {
            return null;
        }

        $employee = Employee::query()->whereKey($user->employee_id)->first(['id']);
        $department = $employee?->latestActiveContract()?->position?->department?->name;

        if (! in_array($department, self::SERVICE_DEPARTMENT_NAMES, true)) {
            return null;
        }

        $ids = self::inServiceDepartments('name', [$department])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        return ['department' => $department, 'employeeIds' => array_values($ids)];
    }
}
