<?php

use Modules\Tracking\Livewire\Concerns\Calendar\BuildsCalendarGrid;
use Modules\Tracking\Livewire\Concerns\Calendar\FiltersCalendarTypes;
use Modules\Tracking\Livewire\Concerns\Calendar\FindsFocusedTypeDates;
use Modules\Tracking\Livewire\Concerns\Calendar\ManagesCalendarTasks;
use Modules\Tracking\Livewire\Concerns\Calendar\PresentsCalendarItems;
use Modules\Tracking\Livewire\Concerns\Calendar\ScopesCalendarPeople;
use Modules\Tracking\Livewire\Concerns\Calendar\ShowsCalendarDay;
use Modules\Tracking\Livewire\Concerns\Calendar\ShowsCalendarLayers;
use Modules\Tracking\Livewire\Concerns\ChecksFinanceVisibility;
use Modules\Tracking\Livewire\Concerns\NavigatesCalendarPeriods;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Tracking\Models\ProposalLocation;

new #[Layout('layouts::desk'), Title('titles.calendar')] class extends Component {
    use BuildsCalendarGrid;
    use ChecksFinanceVisibility;
    use FiltersCalendarTypes;
    use FindsFocusedTypeDates;
    use ManagesCalendarTasks;
    use NavigatesCalendarPeriods;
    use PresentsCalendarItems;
    use ScopesCalendarPeople;
    use ShowsCalendarDay;
    use ShowsCalendarLayers;

    #[Url(except: '')]
    public string $month = '';

    #[Url(except: '')]
    public string $anchorDate = '';

    #[Url(except: 'month')]
    public string $viewMode = 'month';

    #[Url(as: 'types', except: '')]
    public string $shownTypes = '';

    /** @var array<int, string> */
    #[Url(as: 'responsible', except: [])]
    public array $filterEmployeeIds = [];

    #[Url(as: 'people', except: '')]
    public string $peopleScope = '';

    /** @var array<int, string> */
    #[Url(as: 'hide', except: [])]
    public array $hiddenLayers = [];

    /** @return Collection<int, Project> */
    #[Computed]
    public function projectOptions(): Collection
    {
        // Y-16 (D-93): a task hangs off a place.
        return ProposalLocation::query()
            ->with(['city:id,name_en,name_ar', 'program:id', 'centers', 'proposal:id,name'])
            ->orderBy('id')
            ->get(['id', 'proposal_id', 'city_id', 'city_wide', 'program_id']);
    }
};
?>

@php
    $calendar = $this->calendar;
    $today = \Carbon\CarbonImmutable::today();
    $hasEmployee = auth()->user()->employee_id !== null;
    $canAddTask = auth()->user()->can('create', Modules\Tracking\Models\Task::class);
    // Adds other modules offer (leave, holiday, board meeting…). Someone with
    // no add at all gets no Add button instead of an empty dropdown; the
    // click-a-day menu always has "Show this day".
    $dayActions = $this->calendarDayActions;
    $dayPlaceholder = $this::DAY_PLACEHOLDER;
    $canAdd = $canAddTask || $dayActions !== [];

    $proposalTone = function (\Modules\Tracking\Models\Proposal $proposal) use ($today): string {
        if ($proposal->actual_date_end !== null) {
            return 'bg-status-good-soft text-status-good';
        }

        if ($proposal->calendarEndDate()->isBefore($today)) {
            return 'bg-status-critical-soft text-primary dark:text-brand-text';
        }

        return 'bg-status-active-soft text-status-active';
    };

    $projectTone = 'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink';

    // A dot in front of each chip carries the item TYPE, independent of the
    // tone above (which carries its STATUS) — so a Done task and a
    // received transfer both render green fills but stay visually distinguishable.
    $typeDotClasses = [
        'task' => 'bg-status-warn',
        'report' => 'bg-primary dark:bg-status-critical',
        'monthly_report' => 'bg-transparent ring-1 ring-inset ring-primary dark:ring-status-critical',
        'proposal' => 'bg-status-active',
        'transfer' => 'bg-status-good',
        'donor' => 'bg-secondary-dark dark:bg-ink-muted',
        'project' => 'bg-secondary-medium',
        'layer' => 'bg-transparent ring-1 ring-inset ring-secondary-medium',
    ];

    // Literal ring-*/text-* utilities kept as their own arrays (rather than
    // derived from $typeDotClasses with str_replace) because Tailwind only
    // generates a class it can find as a literal token while scanning this
    // file — a runtime-built "ring-status-active" string would never compile.
    $typeRingClasses = [
        'task' => 'ring-status-warn',
        'report' => 'ring-primary',
        'monthly_report' => 'ring-primary',
        'proposal' => 'ring-status-active',
        'transfer' => 'ring-status-good',
        'donor' => 'ring-secondary-dark dark:ring-ink-muted',
        'project' => 'ring-secondary-medium',
    ];

    $typeTextClasses = [
        'task' => 'text-status-warn',
        'report' => 'text-primary dark:text-brand-text',
        'monthly_report' => 'text-primary dark:text-brand-text',
        'proposal' => 'text-status-active',
        'transfer' => 'text-status-good',
        'donor' => 'text-secondary-dark dark:text-ink-faint',
        'project' => 'text-secondary-medium',
    ];

    $typeLabels = [
        'task' => __('tasks.task'),
        'report' => __('calendar.report_deadline'),
        'monthly_report' => __('calendar.monthly_report_due'),
        'proposal' => __('calendar.proposal_deadline'),
        'transfer' => __('calendar.transfer'),
        'donor' => __('calendar.donor_follow_up'),
        'project' => __('calendar.project_timeline'),
    ];

    // A layer's colour (CalendarLayerSource::tone(), a StatusTone value) as a
    // soft filled chip, used by the grid chips, the legend switches and the
    // day list. Literal tokens, for the same Tailwind reason as above.
    $layerToneClasses = [
        'good' => 'bg-status-good text-white dark:text-surface-0',
        'warn' => 'bg-status-warn-soft text-secondary-dark ring-1 ring-inset ring-status-warn/40 dark:text-ink',
        'critical' => 'bg-status-critical-soft text-status-critical-text ring-1 ring-inset ring-status-critical/50',
        'active' => 'bg-status-active-soft text-status-active ring-1 ring-inset ring-status-active',
        'neutral' => 'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink',
    ];

    // The period picker's twelve months, in the page's language.
    $pickerMonths = array_map(fn (int $number): string => \Carbon\CarbonImmutable::create(2000, $number, 1)->translatedFormat('M'), range(1, 12));

    // Which per-day grouping(s) in $calendar back each type, so the grid can
    // tell whether a given day carries the focused type without re-querying.
    $focusedGroupKeys = $this->typeDayGroups();

    // Every per-day grouping, regardless of type — used to tell whether a
    // day has anything on it at all, so its content area can open the
    // day-detail list instead of the "add" menu.
    $allGroupKeys = ['tasksByDay', 'reportsByDay', 'monthlyReportsByDay', 'proposalsByDay', 'transfersByDay', 'donorFollowUpsByDay', 'donorReportsByDay', 'projectStartsByDay', 'projectEndsByDay', 'reviewMeetingsByDay'];

    // What other modules add to the days on screen (leave, holidays…), per day.
    $layerItems = $this->layerItemsByDay;

    $focusedType = $this->focusedType();

    $selectedFilterCount = $this->showsAllStaff() ? 0 : count($filterEmployeeIds);

    // Dates name the year only when it is not this year.
    $periodStart = $calendar['days'][0] ?? $calendar['month'];
    $periodEnd = $calendar['days'] === null ? $calendar['month'] : end($calendar['days']);
    $showsOtherYear = $periodStart->year !== $today->year || $periodEnd->year !== $today->year;
    $periodHeading = match ($viewMode) {
        'month' => $calendar['month']->translatedFormat(__('formats.month_year')),
        'day' => $periodStart->translatedFormat(__($showsOtherYear ? 'formats.date_long' : 'formats.date_long_no_year')),
        default => $periodStart->translatedFormat(__($showsOtherYear ? 'formats.date' : 'formats.date_short')).' – '.$periodEnd->translatedFormat(__($showsOtherYear ? 'formats.date' : 'formats.date_short')),
    };

    $viewOptions = collect(['day', 'four_days', 'week', 'month'])->mapWithKeys(fn (string $key): array => [$key => ['icon' => match ($key) {
        'month' => 'cal',
        'week' => 'board',
        'day' => 'list',
        default => 'table',
    }, 'label' => __('calendar.'.$key), 'test' => 'calendar-view-mode-'.$key]])->all();

    // Weekend columns are shaded from the same default the attendance sheet uses.
    $weekendDays = array_map('intval', explode(',', (string) config('attendance.default_weekends')));
@endphp

<x-desk.register
    class="admin-directory @container/directory"
    heading-id="calendar-heading"
    :title="$this->calendarTitle()"
    :views="$viewOptions"
    :view="$viewMode"
    view-model="viewMode"
>
    @if ($canAdd)
        <x-slot:actions>
            <flux:dropdown position="bottom-end" class="filter-picker">
                <x-button :loading="false" variant="primary" icon="plus" icon:trailing="chevron-down" data-test="calendar-add-button">{{ __('common.add') }}</x-button>
                <flux:menu class="filter-menu">
                    @if ($canAddTask)
                        <flux:menu.item wire:click="openCreateTaskModal" data-test="calendar-add-task-button">
                            <flux:icon.clipboard-document-check variant="micro" class="size-4" />
                            {{ __('tasks.add_task') }}
                        </flux:menu.item>
                    @endif
                    @foreach ($dayActions as $action)
                        <flux:menu.item :href="str_replace($dayPlaceholder, $today->toDateString(), $action['href'])" wire:navigate data-test="calendar-add-action-{{ $action['key'] }}">
                            <flux:icon :name="$action['icon']" variant="micro" class="size-4" />
                            {{ $action['label'] }}
                        </flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        </x-slot:actions>
    @endif

    <x-slot:filters>
        @include('tracking::pages.calendar._index-toolbar')
    </x-slot:filters>

    <div class="mb-3 flex flex-wrap items-center gap-2" data-calendar-toolbar>
        <x-button variant="ghost" size="icon" icon="chevron-left" class="rtl:rotate-180" wire:click="{{ $viewMode === 'month' ? 'previousMonth' : 'previousPeriod' }}" :aria-label="__('common.previous')"  />
        <x-button variant="quiet" size="sm" wire:click="goToToday" data-test="calendar-today-button">{{ __('common.today') }}</x-button>
        <x-button variant="ghost" size="icon" icon="chevron-right" class="rtl:rotate-180" wire:click="{{ $viewMode === 'month' ? 'nextMonth' : 'nextPeriod' }}" :aria-label="__('common.next')"  />
        @include('tracking::pages.calendar._index-period-picker')
    </div>

    @if (! $hasEmployee)
        <x-card flush>
            <x-center-empty-state icon="user" :title="__('calendar.no_linked_employee')" :description="__('calendar.link_your_account_to_see_your_calendar')" />
        </x-card>
    @else
        @include('tracking::pages.calendar._index-focus-banner')

        <div class="grid gap-4 @6xl/directory:grid-cols-[minmax(0,1fr)_16rem]">
        <div
            class="relative overflow-hidden rounded-xl border border-board-line bg-board shadow-card dark:border-transparent dark:shadow-raised"
            x-data="{ menuOpen: false, menuX: 0, menuY: 0, menuDate: '' }"
            x-on:click.away="menuOpen = false"
            x-on:keydown.escape.window="menuOpen = false"
        >
            @if ($viewMode === 'month')
                @include('tracking::pages.calendar._index-month-grid')
            @else
                @include('tracking::pages.calendar._index-period-grid')
            @endif

            <div
                x-show="menuOpen"
                x-transition:enter="transition ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0 -translate-y-1 scale-[.97]" x-transition:enter-end="opacity-100 translate-y-0 scale-100" x-transition:leave="transition ease-in duration-100 motion-reduce:transition-none" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                style="display: none"
                x-cloak
                :style="{ top: menuY + 'px', left: menuX + 'px' }"
                class="fixed z-50 min-w-40 rounded-md border border-secondary-soft bg-white py-1 shadow-lg dark:border-line dark:bg-surface-3 dark:shadow-raised"
                data-test="calendar-context-menu"
            >
                <button
                    type="button"
                    x-on:click="menuOpen = false; $wire.openDayDetail(menuDate)"
                    class="flex w-full cursor-pointer items-center gap-2 px-3 py-2 text-start text-sm text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-white/[0.06]"
                    data-test="calendar-context-show-day"
                >
                    <flux:icon.eye variant="micro" class="size-4" />
                    {{ __('calendar.show_this_day') }}
                </button>
                @if ($canAddTask)
                    <button
                        type="button"
                        x-on:click="menuOpen = false; $wire.openCreateTaskModal(menuDate)"
                        class="flex w-full cursor-pointer items-center gap-2 px-3 py-2 text-start text-sm text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-white/[0.06]"
                        data-test="calendar-context-add-task"
                    >
                        <flux:icon.clipboard-document-check variant="micro" class="size-4" />
                        {{ __('tasks.add_task') }}
                    </button>
                @endif
                @foreach ($dayActions as $action)
                    <a
                        href="{{ $action['href'] }}"
                        x-bind:href="@js($action['href']).replace(@js($dayPlaceholder), menuDate)"
                        wire:navigate
                        class="flex w-full cursor-pointer items-center gap-2 px-3 py-2 text-start text-sm text-secondary-dark hover:bg-secondary-soft dark:text-ink dark:hover:bg-white/[0.06]"
                        data-test="calendar-context-action-{{ $action['key'] }}"
                    >
                        <flux:icon :name="$action['icon']" variant="micro" class="size-4" />
                        {{ $action['label'] }}
                    </a>
                @endforeach
            </div>
        </div>

        @include('tracking::pages.calendar._index-focus-list')

        @include('tracking::pages.calendar._index-unscheduled')
        </div>
    @endif

    @include('tracking::pages.calendar._index-task-modal')

    @include('tracking::pages.calendar._index-day-modal')
</x-desk.register>
