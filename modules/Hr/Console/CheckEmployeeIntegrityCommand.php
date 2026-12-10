<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Journeys\Notifications\JourneyNotice;

/**
 * People, contracts and positions that disagree (HR scenario run 2026-11-26):
 *
 *  - ended        a contract still flagged active after its end date or its
 *                 termination date. The evening deactivation run closes them;
 *                 one left here means that run did not happen.
 *  - inactive     a running contract of an inactive employee: it holds a seat
 *                 for someone who left. Deactivation is now refused while a
 *                 contract runs (ToggleEmployeeStatus); older ones are for HR.
 *  - never_contracted / last_contract_ended
 *                 an active employee with no running or future contract (the
 *                 latter waits for the departed-employees grace period).
 *  - no_manager   an active position without a direct manager, other than
 *                 the top positions (config contracts.top_positions).
 *
 * The HR app also stood down the roles of inactive employees; the hub refuses
 * their sign-in itself and roles are shared with Tracking, so that check is
 * not here. Nothing is repaired: every finding is an HR decision.
 *
 * `--check` is the nightly guard (HrSchedule): it logs what it found, tells
 * HR Syria when the findings changed since the last notice, and exits 1.
 */
class CheckEmployeeIntegrityCommand extends Command
{
    public const NOTICE_CACHE_KEY = 'employees:integrity-check:last-notice';

    private const TOP_POSITIONS = ['Chief Executive Officer'];

    protected $signature = 'employees:integrity-check
        {--check : Log, tell HR Syria and exit 1 when anything disagrees}';

    protected $description = 'List employees, contracts and positions that disagree';

    public function handle(): int
    {
        $findings = $this->findings();

        $this->report($findings);

        if (array_filter($findings) === []) {
            Cache::forget(self::NOTICE_CACHE_KEY);
            $this->components->info('Employees, contracts and positions agree.');

            return self::SUCCESS;
        }

        if (! $this->option('check')) {
            return self::SUCCESS;
        }

        Log::warning('employees:integrity-check found records that disagree', $findings);
        $this->notifyHrSyria($findings);

        return self::FAILURE;
    }

    /**
     * Contracts that are real (not drafts) and not yet terminated.
     *
     * @param  Builder<Contract>  $query
     * @return Builder<Contract>
     */
    private function running(Builder $query, string $today): Builder
    {
        return $query
            ->where('type', '!=', ContractTypeEnum::Draft->value)
            ->where(fn (Builder $q) => $q->whereNull('terminated_at')->orWhereDate('terminated_at', '>', $today))
            ->activeNow();
    }

    /**
     * @return array{ended: list<int>, inactive: list<int>, never_contracted: list<int>, last_contract_ended: list<int>, no_manager: list<int>}
     */
    public function findings(): array
    {
        $today = today()->toDateString();

        $running = fn ($query) => $this->running($query, $today);

        $ended = Contract::query()
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereDate('end_date', '<', $today)
                ->orWhereDate('terminated_at', '<', $today))
            ->orderBy('id')
            ->pluck('id');

        $inactive = Contract::query()
            ->tap($running)
            ->whereHas('employee', fn (Builder $query) => $query->where('is_active', false))
            ->orderBy('id')
            ->pluck('id');

        $withoutContract = Employee::query()
            ->completeRecords()
            ->where('employees.is_active', true)
            ->whereDoesntHave('realContracts', $running)
            ->whereDoesntHave('realContracts', fn (Builder $query) => $query
                ->whereNull('terminated_at')
                ->whereDate('start_date', '>', $today))
            ->withExists('realContracts as has_real_contract')
            ->orderBy('employees.id')
            ->get(['employees.id']);

        $noManager = Position::query()
            ->where('is_active', true)
            ->whereNull('direct_manager_id')
            ->whereNotIn('title_en', config('contracts.top_positions', self::TOP_POSITIONS))
            ->orderBy('id')
            ->pluck('id');

        return [
            'ended' => $this->ints($ended),
            'inactive' => $this->ints($inactive),
            'never_contracted' => $this->ints($withoutContract->reject(fn (Employee $employee): bool => (bool) $employee->getAttribute('has_real_contract'))->pluck('id')),
            'last_contract_ended' => $this->ints($withoutContract->filter(fn (Employee $employee): bool => (bool) $employee->getAttribute('has_real_contract'))->pluck('id')),
            'no_manager' => $this->ints($noManager),
        ];
    }

    /**
     * @param  array<string, list<int>>  $findings
     */
    private function report(array $findings): void
    {
        $labels = [
            'ended' => 'Contracts flagged active after their end or termination date',
            'inactive' => 'Running contracts of inactive employees',
            'never_contracted' => 'Active employees who never had a contract',
            'last_contract_ended' => 'Active employees whose last contract ended',
            'no_manager' => 'Active positions without a direct manager',
        ];

        foreach ($labels as $kind => $label) {
            $ids = $findings[$kind];
            $this->line(sprintf('%s: %d%s', $label, count($ids), $ids === [] ? '' : ' - #'.implode(', #', $ids)));
        }
    }

    /**
     * Once per distinct set of findings: the same list every night is not
     * news, a new or a cleared case is.
     *
     * @param  array<string, list<int>>  $findings
     */
    private function notifyHrSyria(array $findings): void
    {
        $signature = sha1((string) json_encode($findings));

        if (Cache::get(self::NOTICE_CACHE_KEY) === $signature) {
            return;
        }

        $recipients = User::query()
            ->whereHas('roles', fn (Builder $query) => $query->where('name', 'HR-SYR'))
            ->whereHas('employee', fn (Builder $query) => $query->where('is_active', true))
            ->get();

        if ($recipients->isNotEmpty()) {
            $counts = array_map('count', $findings);

            Notification::send($recipients, new JourneyNotice('records-disagree', [
                'total' => array_sum($counts),
                ...$counts,
            ], route('hr.employees.index')));
        }

        Cache::forever(self::NOTICE_CACHE_KEY, $signature);
    }

    /**
     * @param  iterable<int, mixed>  $ids
     * @return list<int>
     */
    private function ints(iterable $ids): array
    {
        return array_values(collect($ids)->map(fn (mixed $id): int => (int) $id)->all());
    }
}
