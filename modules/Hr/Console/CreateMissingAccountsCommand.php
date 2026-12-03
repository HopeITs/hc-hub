<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Modules\Hr\Actions\Contracts\ActivateEmployeeForContract;
use Modules\Hr\Actions\Employees\CreateEmployeeAccount;
use Modules\Hr\Enums\ContractType;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\RecruitmentHiringConversion;

/**
 * One-off repair HR runs by hand for employees who slipped through without a login (an import,
 * contracts saved before activation existed). Accounts are still made by
 * ActivateEmployeeForContract when a contract starts, never by a scheduled sweep.
 *
 * Lists by default; `--apply` creates each account the way a contract would (work email from the
 * username, role "employee"). `--dry-run` always wins over `--apply`. Someone without a username
 * or a running contract is only listed. Employees hired through a converted recruitment offer are
 * left out: the conversion makes their account.
 */
class CreateMissingAccountsCommand extends Command
{
    protected $signature = 'employees:create-missing-accounts
        {--include-inactive : Also include inactive employees with a running contract}
        {--dry-run : Preview without writes, even if --apply is present}
        {--apply : Create the accounts}';

    protected $description = 'Preview or backfill missing employee login accounts';

    public function handle(ActivateEmployeeForContract $activation): int
    {
        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');
        $includeInactive = (bool) $this->option('include-inactive');
        $created = 0;
        $eligible = 0;

        $employees = Employee::query()
            ->completeRecords()
            ->whereDoesntHave('account')
            ->whereNotIn('employees.id', RecruitmentHiringConversion::query()
                ->select('employee_id')
                ->where('status', RecruitmentHiringConversion::STATUS_CONVERTED)
                ->whereNotNull('employee_id'))
            ->unless($includeInactive, fn (Builder $query) => $query->where('employees.is_active', true));

        foreach ($employees->lazyById() as $employee) {
            $contract = $this->runningContract($employee);
            $label = sprintf('#%d %s', $employee->id, $employee->username ?: '(no username)');

            if ($contract === null && ! $employee->is_active) {
                continue;
            }

            $email = CreateEmployeeAccount::workEmail($employee);

            if ($email === null) {
                $this->line("{$label}: skipped, no username to make a work email from");

                continue;
            }

            if ($contract === null) {
                $this->line("{$label}: skipped, no running contract (the account comes with the contract)");

                continue;
            }

            $eligible++;

            if (! $apply) {
                $this->line("{$label}: would get {$email}");

                continue;
            }

            $result = $activation->handle($contract);
            $created += $result === ActivateEmployeeForContract::ACCOUNT_CREATED ? 1 : 0;
            $this->line("{$label}: {$result}");
        }

        $this->components->info($apply
            ? "{$created} account(s) created."
            : "{$eligible} employee(s) with a username and a running contract. Nothing was written; run with --apply to create accounts.");

        return self::SUCCESS;
    }

    private function runningContract(Employee $employee): ?Contract
    {
        return Contract::query()
            ->activeNow()
            ->where('employee_id', $employee->id)
            ->where('type', '!=', ContractType::Draft->value)
            ->whereNull('terminated_at')
            ->latest('start_date')
            ->first();
    }
}
