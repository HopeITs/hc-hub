<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Contracts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Hr\Actions\Employees\CreateEmployeeAccount;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Journeys\OnboardingJourneys;

/**
 * What a real, active contract does to its employee (the old EmployeeActivation):
 * a complete employee awaiting a contract becomes active and gets a card
 * token, and an employee without a login gets one (username@hcsyria.org,
 * role "employee") with its own temporary password (TemporaryPassword), which HR
 * reads on the employee's Contact tab and hands over. Idempotent and serialised
 * on the employee row. Onboarding journeys are not started here.
 */
class ActivateEmployeeForContract
{
    public const NONE = 'none';

    public const ACCOUNT_CREATED = 'account-created';

    public const EMAIL_TAKEN = 'email-taken';

    public function handle(Contract $contract): string
    {
        if ((int) $contract->type === ContractTypeEnum::Draft->value || ! $contract->is_active) {
            return self::NONE;
        }

        [$outcome, $email] = DB::transaction(function () use ($contract): array {
            $employee = Employee::query()->lockForUpdate()->find($contract->employee_id);

            if ($employee === null || $employee->isDraft()) {
                return [self::NONE, null];
            }

            if (! $employee->is_active) {
                $employee->is_active = true;
                $employee->digital_id_token ??= Str::random(64);
                $employee->save();
                $employee->forgetAvatars();
            }

            return $this->createAccountFor($employee);
        });

        $this->announce($outcome, $email);

        return $outcome;
    }

    /**
     * A recruitment hire's account opens by itself on the day their contract
     * starts (hc-hr, decided 2026-12-02): at the hire when it starts today or
     * earlier, otherwise the morning run (employees:open-hire-accounts) on the
     * day. A hire who withdrew before starting never gets one. HR can still
     * open it earlier from the onboarding journey.
     */
    public function openAccountOnStart(Contract $contract): string
    {
        $employee = $contract->employee()->first();

        if (! $contract->is_active
            || (int) $contract->type === ContractTypeEnum::Draft->value
            || $contract->start_date === null
            || $contract->start_date->copy()->startOfDay()->isFuture()
            || ! $employee?->is_active) {
            return self::NONE;
        }

        return $this->ensureAccount($employee);
    }

    /**
     * HR's "Create login account" on an onboarding step: the same login a contract would make,
     * for an employee who is not a draft. Never activates the employee; idempotent.
     */
    public function ensureAccount(Employee $employee): string
    {
        [$outcome, $email] = DB::transaction(function () use ($employee): array {
            $locked = Employee::query()->lockForUpdate()->find($employee->id);

            if ($locked === null || $locked->isDraft()) {
                return [self::NONE, null];
            }

            return $this->createAccountFor($locked);
        });

        $this->announce($outcome, $email);

        if ($outcome === self::ACCOUNT_CREATED) {
            app(OnboardingJourneys::class)->settle($employee);
        }

        return $outcome;
    }

    private function announce(string $outcome, ?string $email): void
    {
        if ($outcome === self::ACCOUNT_CREATED) {
            // The account signs in first with its temporary password
            // (TemporaryPassword); listeners may still pick this up.
            event('hr.employee.account-created', [$email]);
        }
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function createAccountFor(Employee $employee): array
    {
        if ($employee->account()->exists()) {
            return [self::NONE, null];
        }

        $email = CreateEmployeeAccount::workEmail($employee);

        if ($email === null) {
            return [self::NONE, null];
        }

        if (! CreateEmployeeAccount::emailIsFree($email)) {
            Log::warning('Employee activation: work email already in use, no account created.', ['employee_id' => $employee->id]);

            return [self::EMAIL_TAKEN, null];
        }

        app(CreateEmployeeAccount::class)->createLogin($employee, $email);

        return [self::ACCOUNT_CREATED, $email];
    }
}
