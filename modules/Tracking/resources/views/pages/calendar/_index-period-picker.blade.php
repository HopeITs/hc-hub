{{--
    The period heading of calendar/index, a button that opens a month / year
    picker: a year row with arrows and a 4 x 3 grid of the twelve months.
    Alpine keeps the browsed year, so flipping years costs no round trip;
    picking a month calls goToMonth('Y-m') (NavigatesCalendarPeriods).
    Included by ⚡index.blade.php, whose top PHP block defines $calendar,
    $viewMode, $periodHeading, $periodStart, $showsOtherYear, $today and
    $pickerMonths.
--}}
@php
    $pickedMonth = $viewMode === 'month' ? $calendar['month'] : $periodStart;
    $headingNamesYear = $viewMode === 'month' || $showsOtherYear;
@endphp
<div
    class="relative ms-1"
    x-data="{ open: false, year: {{ $pickedMonth->year }} }"
    x-on:click.outside="open = false"
    x-on:keydown.escape.window="if (open) { open = false; $refs.pickerButton.focus() }"
>
    <h2 class="text-base font-bold text-secondary-dark dark:text-ink" aria-live="polite">
        <button
            type="button"
            x-ref="pickerButton"
            x-on:click="open = ! open; year = {{ $pickedMonth->year }}"
            x-bind:aria-expanded="open ? 'true' : 'false'"
            aria-expanded="false"
            aria-haspopup="dialog"
            aria-controls="calendar-period-picker"
            class="inline-flex cursor-pointer items-center gap-1.5 rounded-md px-1.5 py-0.5 hover:bg-secondary-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring dark:hover:bg-surface-2"
            data-test="calendar-period-picker-button"
        >
            <span>{{ $periodHeading }}</span>
            @if (! $headingNamesYear)
                <span class="font-medium text-secondary-medium dark:text-ink-muted">{{ $pickedMonth->year }}</span>
            @endif
            <flux:icon.chevron-down variant="micro" class="size-4 shrink-0 text-secondary-medium transition-transform motion-reduce:transition-none dark:text-ink-muted" x-bind:class="open && 'rotate-180'" />
        </button>
    </h2>

    <div
        x-show="open"
        x-transition:enter="transition ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0 -translate-y-1" x-transition:enter-end="opacity-100 translate-y-0" x-transition:leave="transition ease-in duration-100 motion-reduce:transition-none" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
        style="display: none"
        x-cloak
        id="calendar-period-picker"
        role="dialog"
        aria-label="{{ __('calendar.pick_month') }}"
        class="absolute start-0 top-full z-40 mt-1 w-64 rounded-lg border border-secondary-soft bg-white p-2 shadow-lg dark:border-line dark:bg-surface-3 dark:shadow-raised"
        data-test="calendar-period-picker"
    >
        <div class="mb-2 flex items-center justify-between gap-2">
            <button type="button" x-on:click="year--" aria-label="{{ __('calendar.previous_year') }}" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-md text-secondary-dark hover:bg-secondary-soft focus-visible:outline-2 focus-visible:outline-focus-ring dark:text-ink dark:hover:bg-surface-2" data-test="calendar-period-picker-previous-year">
                <flux:icon.chevron-left variant="micro" class="size-4 rtl:rotate-180" />
            </button>
            <span class="text-sm font-bold text-secondary-dark tabular-nums dark:text-ink" x-text="year" aria-live="polite">{{ $pickedMonth->year }}</span>
            <button type="button" x-on:click="year++" aria-label="{{ __('calendar.next_year') }}" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-md text-secondary-dark hover:bg-secondary-soft focus-visible:outline-2 focus-visible:outline-focus-ring dark:text-ink dark:hover:bg-surface-2" data-test="calendar-period-picker-next-year">
                <flux:icon.chevron-right variant="micro" class="size-4 rtl:rotate-180" />
            </button>
        </div>

        <div class="grid grid-cols-4 gap-1">
            @foreach ($pickerMonths as $index => $monthLabel)
                @php
                    $monthNumber = $index + 1;
                    $isPicked = 'year === '.$pickedMonth->year.' && '.$monthNumber.' === '.$pickedMonth->month;
                    $isCurrent = 'year === '.$today->year.' && '.$monthNumber.' === '.$today->month;
                @endphp
                <button
                    type="button"
                    x-on:click="open = false; $wire.goToMonth(year + '-{{ sprintf('%02d', $monthNumber) }}')"
                    x-bind:class="{ 'bg-secondary-dark text-white dark:bg-ink dark:text-surface-0': {{ $isPicked }}, 'text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-surface-2': ! ({{ $isPicked }}), 'font-bold underline decoration-2 underline-offset-4': {{ $isCurrent }} }"
                    x-bind:aria-current="{{ $isPicked }} ? 'date' : null"
                    x-bind:title="{{ $isCurrent }} ? @js(__('calendar.current_month')) : null"
                    class="cursor-pointer rounded-md px-1 py-1.5 text-center text-sm focus-visible:outline-2 focus-visible:outline-focus-ring"
                    data-test="calendar-period-picker-month-{{ $monthNumber }}"
                >
                    {{ $monthLabel }}
                </button>
            @endforeach
        </div>
    </div>
</div>
