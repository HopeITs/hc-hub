<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Modules\Hr\Actions\Contracts\ActivateEmployeeForContract;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\RecruitmentHiringConversion;
use Throwable;

/**
 * Every morning (07:00): open the account of each recruitment hire whose
 * contract started today or earlier and who has none yet (hc-hr, decided
 * 2026-12-02). A hire whose contract runs at the hire already got theirs then.
 */
class OpenHireAccountsCommand extends Command
{
    protected $signature = 'employees:open-hire-accounts';

    protected $description = 'Open the accounts of recruitment hires whose contract has started';

    public function handle(ActivateEmployeeForContract $activation): int
    {
        $opened = 0;

        RecruitmentHiringConversion::query()
            ->where('status', RecruitmentHiringConversion::STATUS_CONVERTED)
            ->whereNotNull('contract_id')
            ->whereHas('employee', fn ($employee) => $employee->where('is_active', true)->whereDoesntHave('account'))
            ->whereHas('contract', fn ($contract) => $contract->where('is_active', true)->whereDate('start_date', '<=', today()))
            ->with('contract')
            ->each(function (RecruitmentHiringConversion $conversion) use ($activation, &$opened): void {
                try {
                    if ($conversion->contract instanceof Contract
                        && $activation->openAccountOnStart($conversion->contract) === ActivateEmployeeForContract::ACCOUNT_CREATED) {
                        $opened++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        $this->components->info("Accounts opened: {$opened}");

        return self::SUCCESS;
    }
}
