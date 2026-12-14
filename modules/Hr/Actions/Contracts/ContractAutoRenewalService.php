<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Support\Contracts\ContractWorkPatterns;
use Modules\Hr\Support\Contracts\PositionSeats;
use Modules\Hr\Support\Leave\LeaveBalanceService;
use Throwable;

/**
 * The nightly auto-renewal (HR's ContractAutoRenewalService::process()): a
 * contract that ended, was switched inactive by `contracts:deactivate-expired`
 * and still has auto-renew on gets one successor, starting the day after it
 * ended and running to the end of the year.
 *
 * The successor claims its seat through PositionSeats (the source gave its own
 * back when it was deactivated), without a capacity check: it is the same
 * person keeping the same seat. Saving it through Eloquent lets JourneyHooks
 * see it. Switching auto-renew on or off is ToggleAutoRenew, not this class.
 */
class ContractAutoRenewalService
{
    public function __construct(private LeaveBalanceService $leaveBalances) {}

    /**
     * Does this contract wait for the new year? A contract ending in one of
     * config('contracts.renew_at_new_year_months') (October to December) is
     * not renewed the day after it ends, which made renewals of a few days
     * up to 31 December: it is renewed on 1 January, for the whole year.
     */
    public static function waitsForNewYear(Contract $contract): bool
    {
        return $contract->end_date !== null
            && in_array($contract->end_date->month, (array) config('contracts.renew_at_new_year_months', []), true)
            && $contract->end_date->format('m-d') !== '12-31';
    }

    /**
     * The day the renewal of $contract starts: 1 January after it for a
     * contract that waits for the new year, otherwise the day after it ends.
     * The one rule the renewal run, the renewal journey and the departure
     * check (OffboardingJourneys::awaitsAutoRenewal) all read.
     */
    public static function renewalStart(Contract $contract): ?CarbonInterface
    {
        if ($contract->end_date === null) {
            return null;
        }

        return self::waitsForNewYear($contract)
            ? $contract->end_date->copy()->addYear()->startOfYear()
            : $contract->end_date->copy()->addDay();
    }

    /**
     * Ended, set to auto-renew, and waiting for the new year: the contracts
     * city HR is told about (ProcessContractAutoRenewalsCommand) so the gap
     * until 1 January is not a surprise.
     *
     * @return Collection<int, Contract>
     */
    public function waitingForNewYear(?CarbonInterface $asOf = null): Collection
    {
        $asOf ??= today();

        return $this->endedBefore($asOf)
            ->with('employee')
            ->get()
            ->filter(fn (Contract $contract): bool => $contract->canAutoRenew()
                && self::waitsForNewYear($contract)
                && self::renewalStart($contract)->toDateString() > $asOf->toDateString())
            ->values();
    }

    /**
     * @return Collection<int, Contract>
     */
    public function process(?CarbonInterface $asOf = null): Collection
    {
        $asOf ??= today();
        /** @var Collection<int, Contract> $renewed */
        $renewed = collect();

        $this->renewable($asOf)
            ->select(['id'])
            ->chunkById(100, function (Collection $contracts) use ($renewed, $asOf): void {
                foreach ($contracts as $contract) {
                    $renewal = $this->renewIfNeeded((int) $contract->id, $asOf);

                    if ($renewal !== null) {
                        $renewed->push($renewal);
                    }
                }
            });

        return $renewed;
    }

    /**
     * Idempotent: a contract that already has a successor starting the day
     * after it ended is left alone.
     */
    public function renewIfNeeded(int $contractId, CarbonInterface $asOf): ?Contract
    {
        $renewal = DB::transaction(function () use ($contractId, $asOf): ?Contract {
            $source = Contract::query()->with(['payTiers', 'employee'])->whereKey($contractId)->lockForUpdate()->first();

            if (
                $source === null
                || ! $source->auto_renew
                || ! $source->canAutoRenew()
                || $source->end_date === null
                // Still running after tonight: nothing to renew yet.
                || $source->end_date->toDateString() > $asOf->toDateString()
                // Still flagged active after its end: only on its last night
                // (R2-2). One left active past its end is not picked up here.
                || ($source->is_active && $source->end_date->toDateString() !== $asOf->toDateString())
                // A deactivated employee has left: no new contract for them.
                || ! $source->employee?->is_active
            ) {
                return null;
            }

            $start = self::renewalStart($source);

            // Made on the source's last night, dated the next day (R2-2), so
            // it is in place when its first day begins. Ended in October to
            // December: renewed for 1 January, so made on 31 December.
            if ($start->toDateString() > $asOf->copy()->addDay()->toDateString()) {
                return null;
            }

            // Anything real the employee already has after this contract (a
            // renewal made by hand, or on another position) wins.
            if ($this->successorExists($source)) {
                return null;
            }

            $renewal = $source->replicate(['id', 'created_at', 'updated_at']);
            $renewal->forceFill([
                'start_date' => $start->toDateString(),
                // The year of its first day, or of tonight when a missed run catches up.
                'end_date' => ($start->gt($asOf) ? $start : $asOf)->copy()->endOfYear()->toDateString(),
                'terminated_at' => null,
                'termination_reason_id' => null,
                'reason_of_termination' => null,
                'leave_notice_at' => null,
                'leave_carry_over' => null,
                'is_active' => true,
                'auto_renew' => true,
            ]);

            // The days worked at the end of the old term, a day off moved since included.
            if (($lastDays = $source->workWeekdaysOn($source->end_date)) !== null) {
                $renewal->forceFill([
                    'work_weekdays' => implode(',', $lastDays),
                    'work_day_from' => null,
                    'work_day_to' => null,
                ]);
            }

            $renewal->unsetRelation('workPatterns');
            $renewal->save();
            app(ContractWorkPatterns::class)->syncInitial($renewal);

            if (PositionSeats::holdsSeat($renewal->type, true)) {
                PositionSeats::move(null, (int) $renewal->position_id);
            }

            foreach ($source->payTiers as $tier) {
                $renewal->payTiers()->create($tier->only(['condition_en', 'condition_ar', 'amount', 'sort_order']));
            }

            $this->createLeaveBalances($renewal);

            return $renewal->refresh();
        });

        // The next contract is where staff without a login get one. After the
        // commit; a failure is reported and the renewal stands.
        if ($renewal !== null) {
            rescue(fn () => app(ActivateEmployeeForContract::class)->handle($renewal));
        }

        return $renewal;
    }

    /**
     * The run's candidates: ended before $asOf and switched off, or ending on
     * $asOf itself (its last night) whatever its flag: the renewal is made
     * then, dated the next day (R2-2). renewIfNeeded() re-checks the locked row.
     *
     * @return Builder<Contract>
     */
    private function renewable(CarbonInterface $asOf): Builder
    {
        return $this->candidates()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $ended) => $ended
                    ->where('is_active', false)
                    ->whereDate('end_date', '<', $asOf->toDateString()))
                ->orWhereDate('end_date', $asOf->toDateString()));
    }

    /**
     * Ended before $asOf and switched off: what the new-year notice is about.
     *
     * @return Builder<Contract>
     */
    private function endedBefore(CarbonInterface $asOf): Builder
    {
        return $this->candidates()
            ->where('is_active', false)
            ->whereDate('end_date', '<', $asOf->toDateString());
    }

    /**
     * Auto-renew on, never terminated, and the employee still active.
     *
     * @return Builder<Contract>
     */
    private function candidates(): Builder
    {
        return Contract::query()
            ->where('auto_renew', true)
            ->whereNull('terminated_at')
            ->whereNull('termination_reason_id')
            ->whereHas('employee', fn (Builder $employee) => $employee->where('employees.is_active', true));
    }

    /**
     * The renewal is a new contract, so it gets its own leave balances. Inside
     * a savepoint: a balance that cannot be priced (no annual-leave rule on
     * file) is reported and leaves the renewal standing, so one bad row never
     * blocks the whole night's run.
     */
    private function createLeaveBalances(Contract $renewal): void
    {
        try {
            DB::transaction(fn () => $this->leaveBalances->create($renewal));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A real (non-draft) contract of the same employee starting after this one
     * ends, on any position: keeps the run idempotent and never adds a second
     * contract next to one HR already made.
     */
    private function successorExists(Contract $source): bool
    {
        return Contract::query()
            ->whereKeyNot($source->id)
            ->where('employee_id', $source->employee_id)
            ->where('type', '!=', ContractTypeEnum::Draft->value)
            ->whereDate('start_date', '>', $source->end_date->toDateString())
            ->exists();
    }
}
