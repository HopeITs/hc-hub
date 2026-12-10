<?php

use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Hr\Enums\ContractAmendmentStatus;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractWorkPattern;
use Modules\Hr\Support\Contracts\ContractWorkPatterns;
use Modules\Hr\Support\Employees\HrAccess;
use Modules\Hr\Support\Leave\LeaveRequestPricing;

/*
 * The work days & hours of a contract, on its page and on the employee's
 * profile (variant):
 *
 *     <livewire:hr::contracts.work-days :contract-id="$contract->id" />
 *
 * The week as it is worked now (the center's closed days apart), the changes
 * so far, and "Change days off" from a date on, by HR of the city or the
 * employee's direct / technical manager (ContractPolicy::changeWorkDays),
 * without an amendment (ContractWorkPatterns::change()). Not printed: the
 * contract states how many days, never which, so a different number of days
 * is an amendment, and the dialog says where to make one.
 */
new class extends Component {
    /** Saturday first, the way the working week is read here (Carbon numbers). */
    public const array WEEK_ORDER = [6, 0, 1, 2, 3, 4, 5];

    #[Locked]
    public int $contractId;

    /** 'card' on the contract page, 'profile' on the employee's profile. */
    #[Locked]
    public string $variant = 'card';

    public bool $showChange = false;

    /** @var list<int> the working days being picked */
    public array $days = [];

    public ?string $effectiveFrom = null;

    /**
     * The days the picker was last filled with. While the picked days still
     * equal them, a new date refills the picker with that date's days.
     *
     * @var list<int>
     */
    public array $seeded = [];

    public ?string $note = null;

    public function mount(int $contractId, string $variant = 'card'): void
    {
        $this->contractId = $contractId;
        $this->variant = $variant === 'profile' ? 'profile' : 'card';

        Gate::authorize('viewWorkDays', $this->contract());
    }

    public function openChange(): void
    {
        $contract = $this->contract();
        Gate::authorize('changeWorkDays', $contract);

        $this->resetErrorBag();
        $this->days = $this->daysInForce($contract);
        $this->seeded = $this->days;
        // Today, unless an amendment fixed the days on it: then the next free day.
        $this->effectiveFrom = $this->freeDateFrom($contract, today()->toDateString());
        $this->note = null;
        $this->showChange = true;
    }

    public function toggleDay(int $day): void
    {
        $contract = $this->contract();
        Gate::authorize('changeWorkDays', $contract);

        if ($day < 0 || $day > 6 || in_array($day, $this->placeWeekend($contract), true)) {
            return;
        }

        $this->days = in_array($day, $this->days, true)
            ? array_values(array_diff($this->days, [$day]))
            : [...$this->days, $day];
        $this->resetErrorBag('days');
    }

    /** A new date shows that date's days, unless others were already picked. */
    public function updatedEffectiveFrom(): void
    {
        $contract = $this->contract();
        Gate::authorize('changeWorkDays', $contract);

        $this->resetErrorBag('effectiveFrom');

        if (! $this->isDate($this->effectiveFrom)) {
            return;
        }

        if (Contract::parseWeekdays($this->days) === Contract::parseWeekdays($this->seeded)) {
            $this->days = $this->daysInForce($contract, $this->effectiveFrom);
            $this->seeded = $this->days;
        }
    }

    public function save(ContractWorkPatterns $patterns): void
    {
        $contract = $this->contract();
        Gate::authorize('changeWorkDays', $contract);

        $this->validate([
            'effectiveFrom' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], [
            'effectiveFrom' => __('hr_contracts.work_days.effective_from'),
            'note' => __('hr_contracts.work_days.note'),
        ]);

        try {
            $patterns->change($contract, $this->days, (string) $this->effectiveFrom, $this->note, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'effective_from' ? 'effectiveFrom' : $field, $messages[0]);
            }

            return;
        }

        $this->close();
        Flux::toast(variant: 'success', text: __('hr_contracts.work_days.saved'));
    }

    public function close(): void
    {
        $this->reset(['showChange', 'days', 'seeded', 'effectiveFrom', 'note']);
        $this->resetErrorBag();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $patterns = app(ContractWorkPatterns::class);
        $contract = $this->contract();
        $place = $this->placeWeekend($contract);
        $rows = $contract->workPatterns()->with(['author', 'amendment:id,number'])->get();
        $canChange = auth()->user()?->can('changeWorkDays', $contract) ?? false;
        $working = $this->daysInForce($contract);
        $today = today();
        $since = $rows->last(fn (ContractWorkPattern $row): bool => $row->effective_from->lte($today) && $rows->first()->isNot($row));
        $next = $rows->first(fn (ContractWorkPattern $row): bool => $row->effective_from->gt($today));
        $amendmentOnDate = $this->showChange ? $this->amendmentOn($contract, $this->effectiveFrom) : null;

        return [
            'contract' => $contract,
            // A fixed schedule whose days are stated, changed since, or that this viewer may set.
            'visible' => (int) $contract->schedule_mode === ScheduleMode::Fixed->value
                && ($rows->isNotEmpty() || $canChange || $working !== []),
            'canChange' => $canChange,
            'hours' => $this->hoursLabel($contract),
            'week' => $this->week($working, $place),
            'count' => count($working),
            'ownOff' => $working === [] ? '' : $this->names(array_diff(range(0, 6), $working, $place)),
            'centerOff' => $this->names($place),
            'since' => $since ? ['from' => $since->effective_from, 'label' => $this->source($since)] : null,
            'next' => $next ? ['from' => $next->effective_from, 'days' => $next->days() === null ? null : $this->names(array_diff(range(0, 6), $next->days(), $place))] : null,
            'history' => $rows->sortByDesc('effective_from')->values()->map(fn (ContractWorkPattern $row): array => [
                'from' => $row->effective_from,
                'days' => $row->days() === null ? null : $this->names($row->days()),
                'by' => $row->author?->name,
                'note' => $this->source($row),
            ]),
            'picker' => $this->week(Contract::parseWeekdays($this->days), $place),
            'expected' => $patterns->daysPerWeek($contract),
            'amendWay' => $this->showChange ? $this->amendWay($contract) : null,
            'amendmentOnDate' => $amendmentOnDate,
            'freeDate' => $amendmentOnDate !== null ? $this->freeDateFrom($contract, (string) $this->effectiveFrom) : null,
            'affected' => $this->showChange && $this->isDate($this->effectiveFrom)
                ? $patterns->acceptedLeavesFrom($contract, (string) $this->effectiveFrom)
                : collect(),
        ];
    }

    /**
     * The days worked on $on (today by default), without a day the center is
     * closed. Empty when the contract states none (a flexible week).
     *
     * @return list<int>
     */
    private function daysInForce(Contract $contract, ?string $on = null): array
    {
        return array_values(array_diff($contract->workWeekdaysOn($on ?? today()) ?? [], $this->placeWeekend($contract)));
    }

    /** @return list<int> */
    private function placeWeekend(Contract $contract): array
    {
        [$weekend, $source] = app(LeaveRequestPricing::class)->placeWeekendFor($contract);

        return $source === 'default' ? [] : array_values(array_map('intval', $weekend));
    }

    /**
     * @param  list<int>  $working
     * @param  list<int>  $closed
     * @return list<array{day: int, name: string, short: string, working: bool, closed: bool}>
     */
    private function week(array $working, array $closed): array
    {
        return array_map(fn (int $day): array => [
            'day' => $day,
            'name' => $this->dayName($day),
            'short' => now()->startOfWeek(0)->addDays($day)->isoFormat('ddd'),
            'working' => in_array($day, $working, true) && ! in_array($day, $closed, true),
            'closed' => in_array($day, $closed, true),
        ], self::WEEK_ORDER);
    }

    /** The number of the amendment whose days start on $date: a change on it would replace the signed terms. */
    private function amendmentOn(Contract $contract, ?string $date): ?int
    {
        if (! $this->isDate($date)) {
            return null;
        }

        $row = $contract->workPatterns()
            ->with('amendment:id,number')
            ->whereNotNull('contract_amendment_id')
            ->whereDate('effective_from', CarbonImmutable::parse($date)->toDateString())
            ->first();

        return $row?->amendment?->number;
    }

    /** $date, or the first day after it on which no amendment set the days. */
    private function freeDateFrom(Contract $contract, string $date): string
    {
        $taken = $contract->workPatterns()
            ->whereNotNull('contract_amendment_id')
            ->whereDate('effective_from', '>=', CarbonImmutable::parse($date)->toDateString())
            ->pluck('effective_from')
            ->map(fn (mixed $d): string => CarbonImmutable::parse($d)->toDateString())
            ->all();

        $day = CarbonImmutable::parse($date);

        while (in_array($day->toDateString(), $taken, true)) {
            $day = $day->addDay();
        }

        return $day->toDateString();
    }

    /**
     * The way to an amendment from the dialog: make one, open the one already
     * waiting, or, for a role that makes none (a manager), who to ask.
     *
     * @return array{href: ?string, label: string}
     */
    private function amendWay(Contract $contract): array
    {
        $user = auth()->user();

        if ($user?->can('amend', $contract)) {
            return ['href' => route('hr.contracts.amend', $contract->id), 'label' => __('hr_contracts.work_days.make_amendment')];
        }

        $waiting = $contract->amendments()
            ->whereIn('status', [ContractAmendmentStatus::Draft->value, ContractAmendmentStatus::Approved->value])
            ->exists();

        if ($waiting && $user?->can('view', $contract)) {
            return ['href' => route('hr.contracts.amendments.index', $contract->id), 'label' => __('hr_contracts.work_days.open_waiting_amendment')];
        }

        return ['href' => null, 'label' => __(HrAccess::isHr($user) ? 'hr_contracts.work_days.amend_not_now' : 'hr_contracts.work_days.amend_ask_hr')];
    }

    /**
     * "09:00–17:00 · 40 h a week". Each range isolated left-to-right, or
     * Arabic lays it out backwards.
     */
    private function hoursLabel(Contract $contract): ?string
    {
        $time = fn (mixed $v): ?string => filled($v) ? substr((string) $v, 0, 5) : null;
        $shift = fn (mixed $from, mixed $to): ?string => $time($from) && $time($to) ? "\u{2066}".$time($from).'–'.$time($to)."\u{2069}" : null;

        $parts = array_filter([
            $shift($contract->work_hours_from, $contract->work_hours_to),
            $shift($contract->work_hours_2_from, $contract->work_hours_2_to),
            $contract->weekly_hours ? trans_choice('hr_contracts.work_days.weekly_hours', (int) $contract->weekly_hours, ['count' => (int) $contract->weekly_hours]) : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** What set a row: its amendment, named in the viewer's language, else the note. */
    private function source(ContractWorkPattern $row): ?string
    {
        return $row->amendment
            ? __('hr_contracts.work_days.from_amendment', ['number' => $row->amendment->number])
            : $row->note;
    }

    /** @param  array<int, int>  $days */
    private function names(array $days): string
    {
        return collect(self::WEEK_ORDER)
            ->filter(fn (int $day): bool => in_array($day, $days, true))
            ->map(fn (int $day): string => $this->dayName($day))
            ->implode(app()->getLocale() === 'ar' ? '، ' : ', ');
    }

    private function dayName(int $day): string
    {
        return now()->startOfWeek(0)->addDays($day)->translatedFormat('l');
    }

    private function isDate(?string $value): bool
    {
        return filled($value) && strtotime((string) $value) !== false;
    }

    private function contract(): Contract
    {
        return Contract::query()->with('position.center')->findOrFail($this->contractId);
    }
}; ?>

<div data-work-days="{{ $variant }}">
    @if ($visible)
        <x-ui.panel :title="__('hr_contracts.work_days.title')" :subtitle="$variant === 'profile' ? __('hr_contracts.work_days.subtitle') : null">
            @if ($canChange)
                <x-slot:toolbar>
                    <x-button variant="quiet" size="sm" icon="calendar-days" wire:click="openChange" data-test="edit-work-days">
                        {{ __($count === 0 ? 'hr_contracts.work_days.set_days' : 'hr_contracts.work_days.change') }}
                    </x-button>
                </x-slot:toolbar>
            @endif

            <div class="flex flex-col gap-4 p-4">
                @if ($count === 0)
                    <p class="text-sm text-ink-2" data-test="work-days-none">{{ __('hr_contracts.work_days.none_stated') }}</p>
                @else
                    <div class="grid grid-cols-7 gap-1.5" role="list">
                        @foreach ($week as $day)
                            <div role="listitem" @class([
                                'flex flex-col items-center gap-0.5 rounded-lg border px-1 py-2 text-center',
                                'border-ink bg-ink text-surface-0' => $day['working'],
                                'border-dashed border-line text-ink-3' => $day['closed'],
                                'border-line text-ink-2' => ! $day['working'] && ! $day['closed'],
                            ]) title="{{ $day['name'] }}" data-day="{{ $day['day'] }}" data-state="{{ $day['working'] ? 'work' : ($day['closed'] ? 'closed' : 'off') }}">
                                <span class="text-xs font-semibold">{{ $day['short'] }}</span>
                                <span class="text-xs">{{ __('hr_contracts.work_days.tile.'.($day['working'] ? 'work' : ($day['closed'] ? 'closed' : 'off'))) }}</span>
                            </div>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap gap-2 text-sm">
                        <x-ui.tag>{{ trans_choice('hr_contracts.work_days.days_a_week', $count, ['count' => $count]) }}</x-ui.tag>
                        @if ($ownOff !== '')
                            <x-ui.tag>{{ __('hr_contracts.work_days.own_off', ['days' => $ownOff]) }}</x-ui.tag>
                        @endif
                        @if ($centerOff !== '')
                            <x-ui.tag>{{ __('hr_contracts.work_days.center_off', ['days' => $centerOff]) }}</x-ui.tag>
                        @endif
                    </div>
                @endif

                @if ($hours)
                    <p class="text-sm"><span class="font-semibold">{{ __('hr_contracts.work_days.hours') }}:</span> <span class="num">{{ $hours }}</span></p>
                @endif

                @if ($since)
                    <p class="text-sm text-ink-2" data-test="work-days-since">
                        {{ __('hr_contracts.work_days.since', ['date' => $since['from']->format('d/m/Y')]) }}@if ($since['label']) · {{ $since['label'] }}@endif
                    </p>
                @endif
                @if ($next && $next['days'] !== null)
                    <p class="text-sm text-ink-2" data-test="work-days-next">{{ __('hr_contracts.work_days.next', ['date' => $next['from']->format('d/m/Y'), 'days' => $next['days'] ?: '—']) }}</p>
                @endif

                @if ($history->count() > 1)
                    <details class="text-sm">
                        <summary class="cursor-pointer font-semibold">{{ trans_choice('hr_contracts.work_days.changes', $history->count() - 1, ['count' => $history->count() - 1]) }}</summary>
                        <ul class="mt-2 flex flex-col gap-1.5">
                            @foreach ($history as $row)
                                <li class="flex flex-wrap gap-x-2">
                                    <span class="num font-semibold">{{ $row['from']->format('d/m/Y') }}</span>
                                    <span>{{ $row['days'] ?? __('hr_contracts.work_days.back_to_range') }}</span>
                                    @if ($row['note'])
                                        <span class="text-ink-2">· {{ $row['note'] }}</span>
                                    @endif
                                    @if ($row['by'])
                                        <span class="text-ink-3">· {{ $row['by'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </div>
        </x-ui.panel>

        @if ($canChange)
            <x-ui.modal wire:model="showChange" size="md" :title="__('hr_contracts.work_days.change')" submit="save" close="close">
                @if ($showChange)
                    <div class="flex flex-col gap-5">
                        <div>
                            <p class="mb-1 text-sm font-semibold">{{ __('hr_contracts.work_days.working_days') }}</p>
                            <div class="grid grid-cols-7 gap-1.5" role="group" aria-label="{{ __('hr_contracts.work_days.working_days') }}">
                                @foreach ($picker as $day)
                                    <button type="button" wire:click="toggleDay({{ $day['day'] }})" @disabled($day['closed'])
                                        aria-pressed="{{ $day['working'] ? 'true' : 'false' }}" title="{{ $day['name'] }}" data-test="pick-day-{{ $day['day'] }}"
                                        @class([
                                            'flex flex-col items-center gap-0.5 rounded-lg border px-1 py-2 text-center',
                                            'border-ink bg-ink text-surface-0' => $day['working'],
                                            'cursor-not-allowed border-dashed border-line text-ink-3' => $day['closed'],
                                            'border-line text-ink-2 hover:border-ink' => ! $day['working'] && ! $day['closed'],
                                        ])>
                                        <span class="text-xs font-semibold">{{ $day['short'] }}</span>
                                        <span class="text-xs">{{ __('hr_contracts.work_days.tile.'.($day['working'] ? 'work' : ($day['closed'] ? 'closed' : 'off'))) }}</span>
                                    </button>
                                @endforeach
                            </div>
                            @error('days')
                                <p class="mt-1 text-sm text-status-critical">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- The number of days is a contract term: said as it changes, with the way to change it. --}}
                        @if ($expected !== null)
                            @if (count($days) !== $expected)
                                <div class="rounded-lg border-2 border-ink px-3 py-3 text-sm" role="status" data-test="work-days-count-differs">
                                    <p class="font-semibold">{{ __('hr_contracts.work_days.count_differs', ['expected' => $expected, 'count' => count($days)]) }}</p>
                                    <p class="mt-1 text-ink-2">{{ __('hr_contracts.work_days.count_differs_hint') }}</p>
                                    @if ($amendWay)
                                        @if ($amendWay['href'])
                                            <a href="{{ $amendWay['href'] }}" wire:navigate class="mt-2 inline-flex font-semibold underline underline-offset-4" data-test="work-days-amend-way">{{ $amendWay['label'] }}</a>
                                        @else
                                            <p class="mt-2 text-ink-2" data-test="work-days-amend-way">{{ $amendWay['label'] }}</p>
                                        @endif
                                    @endif
                                </div>
                            @else
                                <p class="text-sm text-ink-2">{{ trans_choice('hr_contracts.work_days.keep_count', $expected, ['count' => $expected]) }}</p>
                            @endif
                        @endif

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <flux:input type="date" wire:model.live="effectiveFrom" :label="__('hr_contracts.work_days.effective_from')" data-test="work-days-from" />
                                @if ($amendmentOnDate !== null)
                                    {{-- Said as soon as the date is picked, with the way out. --}}
                                    <div class="mt-2 rounded-lg border border-ink px-3 py-2 text-sm" role="status" data-test="work-days-date-taken">
                                        <p>{{ __('hr_contracts.work_days.amendment_on_date', ['number' => $amendmentOnDate]) }}</p>
                                        <x-button variant="quiet" size="sm" class="mt-2" wire:click="$set('effectiveFrom', '{{ $freeDate }}')" data-test="work-days-use-date">
                                            {{ __('hr_contracts.work_days.use_date', ['date' => CarbonImmutable::parse($freeDate)->format('d/m/Y')]) }}
                                        </x-button>
                                    </div>
                                @endif
                            </div>
                            <flux:input wire:model="note" maxlength="255" :label="__('hr_contracts.work_days.note')" />
                        </div>

                        @if ($affected->isNotEmpty())
                            <div class="rounded-lg border border-ink px-3 py-2 text-sm" role="status">
                                <p class="font-semibold">{{ trans_choice('hr_contracts.work_days.affected', $affected->count(), ['count' => $affected->count()]) }}</p>
                                <ul class="mt-1 list-disc ps-5 text-ink-2">
                                    @foreach ($affected as $leave)
                                        <li class="num">{{ $leave->start_at->format('d/m/Y') }} – {{ $leave->end_at->format('d/m/Y') }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <p class="text-sm text-ink-2">{{ __('hr_contracts.work_days.explain') }}</p>
                    </div>
                @endif
            </x-ui.modal>
        @endif
    @endif
</div>
