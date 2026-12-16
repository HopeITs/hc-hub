<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Leave;

use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;

/**
 * The leave types an employee is offered on their current contract, each with
 * what is left of it in the leave form's own words. One list for the leave
 * form's type select (ManagesLeaveRequestForm::requestBalances) and the Desk's
 * "Request leave" card (N06), so the card never offers a type the form refuses.
 */
final readonly class LeaveTypeOptions
{
    public function __construct(
        private LeaveEligibility $eligibility,
        private LeaveRequestPricing $pricing,
    ) {}

    /**
     * The requestable balances of $contract (from LeaveContext::contractOf),
     * plus $keep: an edited request's own balance, which is not asked again.
     *
     * @return list<array{id: int, label: string, remaining: string, annual: bool}>
     */
    public function for(Employee $employee, Contract $contract, ?int $keep = null): array
    {
        $hoursPerDay = $this->pricing->hoursPerDayFor($contract);

        return array_values($contract->leaveBalances
            ->filter(fn (LeaveBalance $balance): bool => (int) $balance->id === $keep || $this->eligibility->reasonAgainst($employee, $balance, $contract->leaveBalances) === null)
            ->sortBy('type_id')
            ->map(fn (LeaveBalance $balance): array => [
                'id' => (int) $balance->id,
                'label' => (string) $balance->leaveType?->name,
                'remaining' => LeaveFormat::hours($this->eligibility->remainingHours($balance), $hoursPerDay),
                'annual' => $balance->isAnnual(),
            ])
            ->all());
    }
}
