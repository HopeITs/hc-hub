<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Journeys;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Recruitment\Access;
use Modules\Hr\Support\Recruitment\Notifications\NewEmployeeWelcome;

/**
 * "Let's welcome X to the team".
 *
 * It used to go to the whole city the moment the first contract was saved,
 * weeks before the person started. It now goes on the day their first
 * contract starts, to the people they will work with: staff of the same city
 * on a position in the same department. A position with no department falls
 * back to the city.
 *
 * employees.welcomed_at makes it once only: the hire and the daily run
 * (hr:send-new-colleague-welcomes) may both reach the same person.
 */
class NewColleagueWelcome
{
    /** After a contract is saved: welcomes now when it already started, else leaves it to the daily run. */
    public function forContract(Contract $contract): void
    {
        $employee = $contract->employee;

        if ($employee === null || $employee->welcomed_at !== null || ! $this->isFirstContract($employee, $contract)) {
            return;
        }

        if ($contract->start_date === null || $contract->start_date->isAfter(today())) {
            return;
        }

        $this->send($employee, $contract);
    }

    /** The daily run: every first contract that has started and nobody was told about. */
    public function sendDue(): int
    {
        $sent = 0;

        Employee::query()
            ->whereNull('welcomed_at')
            ->where('is_active', true)
            ->whereHas('allContracts', fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->where('type', '!=', ContractType::Draft->value)
                ->whereDate('start_date', '<=', today()))
            ->chunkById(100, function (Collection $employees) use (&$sent): void {
                foreach ($employees as $employee) {
                    $contract = $employee->allContracts()->orderBy('start_date')->orderBy('id')->first();

                    if ($contract !== null && $this->isFirstContract($employee, $contract)) {
                        $sent += (int) $this->send($employee, $contract);
                    }
                }
            });

        return $sent;
    }

    /** @return Builder<User> */
    public function recipients(Employee $employee, Contract $contract): Builder
    {
        $departmentId = $contract->position?->department_id;
        $query = Access::broadcastRecipientsQuery($employee->city_id)
            ->where('employee_id', '!=', $employee->getKey());

        if ($departmentId === null) {
            return $query;
        }

        return $query->whereHas('employee.contracts.position', fn (Builder $position): Builder => $position
            ->where('department_id', $departmentId));
    }

    private function isFirstContract(Employee $employee, Contract $contract): bool
    {
        return $employee->allContracts()->count() === 1
            && (int) $contract->type !== ContractType::Draft->value
            && $contract->is_active;
    }

    private function send(Employee $employee, Contract $contract): bool
    {
        // Claimed first, so two runs never welcome the same person twice.
        $claimed = DB::table('employees')
            ->where('id', $employee->getKey())
            ->whereNull('welcomed_at')
            ->update(['welcomed_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $employee->welcomed_at = now();
        $notification = new NewEmployeeWelcome($employee);

        $this->recipients($employee, $contract)->chunkById(100, function (Collection $users) use ($notification): void {
            Notification::send($users, $notification);
        });

        return true;
    }
}
