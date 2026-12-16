<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Desk;

use Modules\Core\Models\User;
use Modules\Hr\Support\Leave\LeaveContext;
use Modules\Hr\Support\Leave\LeaveRequestDraft;
use Modules\Hr\Support\Leave\LeaveTypeOptions;

/**
 * The Desk's "Request leave" card (hr-request-leave, D16): who is offered it
 * and the leave types it lists. It only builds a link to the one leave form
 * (hr.leave.index ?new=1&balance=&date=&to=); nothing is sent from the card.
 */
final class RequestLeave
{
    /**
     * An employee who may request their own leave and has a type left to take.
     */
    public static function allows(User $user): bool
    {
        return $user->employee_id !== null
            && $user->can('leaves.create')
            && $user->can('leaves.view-own')
            && self::types($user) !== [];
    }

    /**
     * The types the leave form offers the viewer, each with what is left of it.
     *
     * @return list<array{id: int, label: string, remaining: string, annual: bool}>
     */
    public static function types(User $user): array
    {
        $employeeId = $user->employee_id;

        if ($employeeId === null) {
            return [];
        }

        return once(function () use ($employeeId): array {
            $employee = LeaveRequestDraft::employeeQuery()->whereKey($employeeId)->first();
            $contract = $employee === null ? null : LeaveContext::contractOf((int) $employee->id);

            return $contract === null ? [] : app(LeaveTypeOptions::class)->for($employee, $contract);
        });
    }
}
