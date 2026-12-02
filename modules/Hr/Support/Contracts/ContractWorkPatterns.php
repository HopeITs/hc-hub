<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Contracts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\AttendanceMonth;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractAmendment;
use Modules\Hr\Models\ContractWorkPattern;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Support\Leave\LeaveRequestPricing;
use Modules\Hr\Support\Recruitment\ActivityLogger;

/**
 * The one place that writes contract_work_patterns: the days a contract
 * works from a date on (Contract::workWeekdaysOn() reads them back). With no
 * row, the contract's own terms say it (its picked days, or its day range).
 *
 * - The composer's picked days are the contract's first row (syncInitial()).
 * - HR or the employee's manager moves the days on a date without an
 *   amendment (change()): the number of days is a contract term, which days is not.
 * - An amendment that changes the week adds a row from its own date (fromAmendment()).
 * - Whatever writes the first change also writes the days the contract had
 *   from its start (ensureStart()), so the months before keep them.
 */
class ContractWorkPatterns
{
    /** The amendable terms that say which days are worked. */
    public const array DAY_TERMS = ['work_weekdays', 'work_day_from', 'work_day_to', 'schedule_mode'];

    public function __construct(private LeaveRequestPricing $pricing) {}

    /**
     * The composer saved the contract: its stated days are its row from its
     * start date (picked days always, a day range only when later rows exist).
     */
    public function syncInitial(Contract $contract): void
    {
        if ($contract->start_date === null) {
            return;
        }

        $start = $contract->start_date->toDateString();

        DB::transaction(function () use ($contract, $start): void {
            $contract->workPatterns()->whereDate('effective_from', '<=', $start)->delete();

            $days = Contract::termsDays($contract->getAttributes());
            $later = $contract->workPatterns()->whereDate('effective_from', '>', $start)->exists();

            if ($days !== null && ($contract->workWeekdays() !== null || $later)) {
                $contract->workPatterns()->create([
                    'weekdays' => implode(',', $days),
                    'effective_from' => $start,
                    'created_by' => auth()->id(),
                ]);
            }
        });

        $contract->unsetRelation('workPatterns');
    }

    /**
     * An amendment changed the contract's week: from its date the week is the
     * amendment's (its picked days, or none: the range and the center's weekend).
     */
    public function fromAmendment(ContractAmendment $amendment): void
    {
        $contract = $amendment->contract;
        $from = $amendment->effective_from->toDateString();
        $days = Contract::termsDays($amendment->terms_after ?? []);

        $this->ensureStart($contract, Contract::termsDays($amendment->terms_before ?? []));

        // The signed sheet decides the week from its date: a day off moved by
        // hand on or after it was about the old week, and goes.
        $contract->workPatterns()
            ->whereNull('contract_amendment_id')
            ->whereDate('effective_from', '>=', $from)
            ->delete();

        $this->putOn($contract, $from, [
            'weekdays' => $days === null ? null : implode(',', $days),
            'contract_amendment_id' => $amendment->id,
            'created_by' => $amendment->approved_by ?? auth()->id(),
            'note' => null,
        ]);

        $contract->unsetRelation('workPatterns');
    }

    /**
     * Move the day(s) off from $from on: the same number of working days, none
     * of them the place's day off, inside the contract's term and outside any
     * attendance month HR has locked.
     *
     * @param  array<int, int|string>  $days
     *
     * @throws ValidationException
     */
    public function change(Contract $contract, array $days, string $from, ?string $note = null, ?User $by = null): ContractWorkPattern
    {
        $days = Contract::parseWeekdays($days);
        $date = CarbonImmutable::parse($from)->startOfDay();

        $this->assertChangeable($contract, $days, $date);

        // A day range has no row yet: the days before the change are its range.
        $this->ensureStart($contract, $contract->workWeekdaysOn($date->subDay()));

        $pattern = DB::transaction(fn (): ContractWorkPattern => $this->putOn($contract, $date->toDateString(), [
            'weekdays' => implode(',', $days),
            'contract_amendment_id' => null,
            'created_by' => $by?->id,
            'note' => filled($note) ? trim((string) $note) : null,
        ]));

        $contract->unsetRelation('workPatterns');

        app(ActivityLogger::class)->log(
            'work-days-changed',
            subject: $contract,
            causer: $by,
            properties: ['work_weekdays' => implode(',', $days), 'effective_from' => $date->toDateString()],
            logName: 'contract',
        );

        return $pattern;
    }

    /**
     * How many days a week the contract states: the number a moved day off
     * must keep. Null when it states none.
     */
    public function daysPerWeek(Contract $contract): ?int
    {
        $days = Contract::termsDays($contract->getAttributes());

        return $days === null ? null : count($days);
    }

    /**
     * Accepted leave from $from on, so it is seen before moving a day off under it.
     *
     * @return Collection<int, LeaveRequest>
     */
    public function acceptedLeavesFrom(Contract $contract, string $from): Collection
    {
        return LeaveRequest::query()
            ->whereHas('leaveBalance', fn (Builder $query) => $query->where('contract_id', $contract->id))
            ->where('status', LeaveRequestStatus::Accepted->value)
            ->whereDate('end_at', '>=', CarbonImmutable::parse($from)->toDateString())
            ->orderBy('start_at')
            ->get();
    }

    /**
     * The row from the contract's start, when none covers it yet. Nothing for
     * a flexible week.
     *
     * @param  list<int>|null  $days
     */
    private function ensureStart(Contract $contract, ?array $days): void
    {
        if ($contract->start_date === null || $days === null) {
            return;
        }

        $start = $contract->start_date->toDateString();

        if (! $contract->workPatterns()->whereDate('effective_from', '<=', $start)->exists()) {
            $contract->workPatterns()->create(['weekdays' => implode(',', $days), 'effective_from' => $start]);
        }
    }

    /**
     * The row from $date, replaced or created. Found by whereDate: a date
     * column can come back with a time of day on SQLite.
     *
     * @param  array<string, mixed>  $values
     */
    private function putOn(Contract $contract, string $date, array $values): ContractWorkPattern
    {
        $row = $contract->workPatterns()->whereDate('effective_from', $date)->first();

        if ($row !== null) {
            $row->update($values);

            return $row;
        }

        return $contract->workPatterns()->create($values + ['effective_from' => $date]);
    }

    /**
     * @param  list<int>  $days
     *
     * @throws ValidationException
     */
    private function assertChangeable(Contract $contract, array $days, CarbonImmutable $date): void
    {
        $fail = function (string $field, string $key, array $params = []): never {
            throw ValidationException::withMessages([
                $field => __('hr_contracts.work_days.errors.'.$key, $params),
            ]);
        };

        if (! $contract->is_active || $contract->hasEndedByTermination() || (int) $contract->type === ContractTypeEnum::Draft->value) {
            $fail('days', 'contract_not_in_force');
        }

        if ($days === []) {
            $fail('days', 'none');
        }

        [$placeWeekend, $source] = $this->pricing->placeWeekendFor($contract);

        if ($source !== 'default' && array_intersect($days, $placeWeekend) !== []) {
            $fail('days', 'center_day_off');
        }

        $expected = $this->daysPerWeek($contract);

        if ($expected !== null && count($days) !== $expected) {
            $fail('days', 'count', ['count' => $expected]);
        }

        if ($contract->start_date === null || $date->lt($contract->start_date->startOfDay())
            || ($contract->end_date !== null && $date->gt($contract->end_date->startOfDay()))) {
            $fail('effective_from', 'outside_term');
        }

        // In force until a termination dated later (R2-3b), not past it.
        if ($contract->hasPendingTermination() && $date->gt($contract->terminated_at->copy()->startOfDay())) {
            $fail('effective_from', 'after_termination', ['date' => $contract->terminated_at->format('d-m-Y')]);
        }

        // The days an amendment set on its date are the signed terms.
        if ($contract->workPatterns()->whereDate('effective_from', $date->toDateString())->whereNotNull('contract_amendment_id')->exists()) {
            $fail('effective_from', 'amendment_date');
        }

        $locked = AttendanceMonth::query()
            ->where('employee_id', $contract->employee_id)
            ->whereNotNull('locked_at')
            ->whereDate('month', '>=', $date->startOfMonth()->toDateString())
            ->orderBy('month')
            ->first();

        if ($locked !== null) {
            $fail('effective_from', 'month_locked', ['month' => $locked->month->format('m/Y')]);
        }
    }
}
