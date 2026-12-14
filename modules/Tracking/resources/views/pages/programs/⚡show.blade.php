<?php

use Modules\Tracking\Actions\Targets\SetProgramDonorAttribution;
use Modules\Tracking\Enums\DonorAttribution;
use Modules\Tracking\Enums\MonthlyReportStatus;
use Modules\Tracking\Livewire\Concerns\AddsQuickTask;
use Modules\Tracking\Livewire\Concerns\Programs\LinksProgram;
use Modules\Tracking\Livewire\Concerns\Programs\ManagesProgramPlans;
use Modules\Tracking\Livewire\Concerns\Programs\ManagesProgramResults;
use Modules\Tracking\Livewire\Concerns\Programs\ManagesProgramTasks;
use Modules\Tracking\Livewire\Concerns\Programs\ReadsProgramDelivery;
use Modules\Tracking\Livewire\Concerns\Programs\TracksProgramHealth;
use Modules\Tracking\Livewire\Concerns\Results\FiltersResultsChain;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Core\Models\Program;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Risk;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Support\Locations\MonthlyReportsAtRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts::desk'), Title('titles.program')] class extends Component
{
    use AddsQuickTask;
    use FiltersResultsChain;
    use LinksProgram;
    use ManagesProgramPlans;
    use ManagesProgramResults;
    use ManagesProgramTasks;
    use ReadsProgramDelivery;
    use TracksProgramHealth;

    #[Locked]
    public int $programId;

    /** The tabs the page offers, in order; the first is the default. */
    public const TABS = ['overview', 'tasks', 'plans', 'results'];

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /** The donor attribution picked in the overview settings; saved on change. */
    public string $donorAttribution = '';

    public function mount(Program $program): void
    {
        $this->programId = $program->id;
        $this->donorAttribution = $program->donor_attribution instanceof DonorAttribution ? $program->donor_attribution->value : DonorAttribution::Shared->value;
        $this->tab = $this->resolveTab($this->tab);
        $this->adoptLegacyChainCenter();
    }

    public function updatedTab(): void
    {
        $this->tab = $this->resolveTab($this->tab);
    }

    /** A known tab, or the overview for anything else (old saved links included). */
    protected function resolveTab(string $tab): string
    {
        return in_array($tab, self::TABS, true) ? $tab : 'overview';
    }

    public function updatedDonorAttribution(string $attribution): void
    {
        $this->setDonorAttribution($attribution);
    }

    /**
     * Set how this program combines one indicator's targets across donors
     * (D-40/D-46). Unknown values are ignored.
     */
    public function setDonorAttribution(string $attribution): void
    {
        $value = DonorAttribution::tryFrom($attribution);

        if ($value === null) {
            return;
        }

        app(SetProgramDonorAttribution::class)->handle($this->program, $value);

        unset($this->program);

        Flux::toast(variant: 'success', text: __('programs.donor_attribution_saved'));
    }

    /**
     * Last finished month's monthly reports across this program's projects:
     * how many exist and how many MEAL has validated. Null without report access.
     *
     * @return array{month: string, key: string, total: int, validated: int}|null
     */
    #[Computed]
    public function lastMonthReports(): ?array
    {
        if (auth()->user()?->can('reports.view') !== true) {
            return null;
        }

        $month = CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();
        // Y-16 (D-93): a report belongs to a template, and a template reaches
        // a place; the program's reports are the ones at its places.
        $reports = collect(app(MonthlyReportsAtRows::class)->reportsByRow($this->allProjects, ['id', 'report_template_id', 'period', 'status']))
            ->flatten(1)
            ->filter(fn (MonthlyReport $report): bool => $report->period->toDateString() === $month->toDateString());

        return [
            'month' => $month->translatedFormat('F'),
            'key' => $month->format('Y-m'),
            'total' => $reports->count(),
            'validated' => $reports->where('status', MonthlyReportStatus::Validated)->count(),
        ];
    }

    #[Computed]
    public function program(): Program
    {
        return Program::query()
            ->select(['id', 'strategy_id', 'manager_id', 'donor_attribution', 'updated_at'])
            ->selectSub(
                Risk::query()
                    ->selectRaw('count(*)')
                    ->where('happened', false)
                    ->whereIn('proposal_location_id', ProposalLocation::query()
                        ->select('id')
                        ->whereColumn('program_id', 'programs.id')),
                'open_risks_count',
            )
            ->with([
                'strategy:id,name,start_year,end_year',
                'manager:id,first_name_en,last_name_en,first_name_ar,last_name_ar',
            ])
            ->withCount(['annualPlans', 'results'])
            ->findOrFail($this->programId);
    }

    /**
     * Every place under this program (Y-16, D-93) — used to name and group
     * tasks on the Tasks tab and to reach the program's monthly reports.
     *
     * @return Collection<int, ProposalLocation>
     */
    #[Computed]
    public function allProjects(): Collection
    {
        return ProposalLocation::query()
            ->select(['id', 'proposal_id', 'slug', 'city_id', 'city_wide', 'program_id'])
            ->where('program_id', $this->programId)
            ->with(['city:id,name_en,name_ar', 'program:id', 'centers', 'proposal:id,name'])
            ->get()
            ->sortBy(fn (ProposalLocation $row): string => $row->headline())
            ->values();
    }

    /**
     * Tasks reachable from this program: raised straight against the
     * program or against one of its places.
     *
     * @return Collection<int, Task>
     */
    #[Computed]
    public function tasks(): Collection
    {
        return $this->scopeToProgramTasks(Task::query())
            ->select(['id', 'parent_task_id', 'source_type', 'source_id', 'title', 'status', 'priority', 'due_date', 'created_by', 'kind', 'reportable_type', 'reportable_id'])
            ->with([
                'taskAssignees.employee:id,first_name_en,last_name_en,first_name_ar,last_name_ar',
            ])
            ->orderByRaw('due_date is null, due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * The place a task lands on, for grouping on the Tasks tab: a
     * place-sourced task names itself (Y-16, D-93). A program-direct task has
     * no place and groups separately.
     */
    protected function taskProjectId(Task $task): ?int
    {
        return $task->source_type === 'proposal_location' ? $task->source_id : null;
    }

    /**
     * Raise a task straight against this program — the source is always this
     * program, never one of its projects: a task tied to a project's own
     * delivery is added from that project's page instead.
     *
     * @return array{type: string, id: int}
     */
    protected function quickTaskSource(): array
    {
        return ['type' => 'program', 'id' => $this->programId];
    }

    /**
     * "Goes to" starts on the project being viewed on the Tasks tab, else the program itself.
     */
    protected function quickTaskTarget(): string
    {
        if ($this->taskGroupBy === 'project' && str_starts_with($this->taskBucket, 'project-')) {
            return 'location:'.(int) substr($this->taskBucket, strlen('project-'));
        }

        return 'program';
    }

    protected function quickTaskCreated(): void
    {
        unset($this->tasks);
    }

    /**
     * The tab bar. `alert` marks a tab holding something past due.
     *
     * @return array<int, array{key: string, label: string, count: int|null, alert: bool}>
     */
    #[Computed]
    public function tabs(): array
    {
        $tones = array_column($this->attention, 'tone');

        return [
            ['key' => 'overview', 'label' => __('programs.tab_overview'), 'count' => null, 'alert' => in_array('critical', $tones, true)],
            ['key' => 'tasks', 'label' => __('common.tasks'), 'count' => $this->tasks->count(), 'alert' => $this->healthFigures['pastDueTasks'] > 0],
            ['key' => 'plans', 'label' => __('programs.annual_plans'), 'count' => $this->program->annual_plans_count, 'alert' => false],
            ['key' => 'results', 'label' => __('programs.results'), 'count' => $this->program->results_count, 'alert' => false],
        ];
    }
};
?>

<section class="dk-story dk-prog @container/detail flex flex-col gap-6" data-story>
    @php
        $program = $this->program;
        $figures = $this->healthFigures;
        $verdict = $this->healthVerdict;
        $attention = $this->attention;
        $alarms = count(array_filter($attention, fn (array $item): bool => $item['tone'] === 'critical'));
        $warnings = count($attention) - $alarms;
        $funding = $this->programFunding;
        $openTaskCount = $this->tasks->where('status', '!=', \Modules\Tracking\Enums\TaskStatus::Done)->count();
    @endphp

    <div>
        <x-ui.detail-header
            :back="\App\Support\BackUrl::for(route('programs.index'))"
            :breadcrumbs="array_values(array_filter([
                $program->strategy ? ['label' => __('common.strategies'), 'url' => route('strategies.index')] : null,
                $program->strategy ? ['label' => $program->strategy->name, 'url' => route('strategies.show', $program->strategy)] : ['label' => __('common.strategy_not_assigned')],
                ['label' => $program->name],
            ]))"
            :title="$program->name"
            :unread="app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'program', $program->id)"
        >
            @can('update', $program)
                <x-slot:actions>
                    <x-button variant="quiet" icon="link" wire:click="openLinkModal" data-test="link-program-button">{{ __('programs.link_strategy_and_manager') }}</x-button>
                </x-slot:actions>
            @endcan

            <x-slot:summary>
        @if (Route::has('hr.settings.programs.show'))
            {{-- The program's positions and headcount are HR's page; this is the one way to it since the lists became one. --}}
            <a href="{{ route('hr.settings.programs.show', $program) }}" wire:navigate class="w-fit text-xs font-semibold text-secondary-medium underline hover:text-primary dark:text-ink-muted dark:hover:text-brand-text" data-test="program-staffing-link">{{ __('programs.staffing_link') }}</a>
        @endif

        {{-- Who and what: the three facts a reader asks first. --}}
        <div class="dk-prog-h">
            <div class="min-w-0">
                <dl class="dk-prog-meta">
                    <div>
                        <dt>{{ __('programs.linked_strategy') }}</dt>
                        <dd>
                            @if ($program->strategy)
                                <a href="{{ route('strategies.show', $program->strategy) }}" wire:navigate>{{ $program->strategy->name }}</a>
                            @else
                                <span class="dk-muted">{{ __('common.not_assigned') }}</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>{{ __('programs.direct_manager') }}</dt>
                        <dd class="dk-prog-person">
                            @if ($program->manager)
                                <x-ui.avatar :src="\Modules\Hr\Models\Employee::avatarUrl($program->manager->id)" class="dk-av" aria-hidden="true" data-program-manager-photo />
                            @endif
                            <span>{{ $program->manager?->name ?? __('common.not_assigned') }}</span>
                            @if ($program->manager)
                                <span class="sr-only" dir="auto" lang="{{ \App\Enums\Locale::current()->other()->value }}">{{ $program->manager->secondary_name }}</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>{{ __('programs.updated') }}</dt>
                        <dd>{{ $program->updated_at?->translatedFormat(__('formats.date')) ?? '—' }}</dd>
                    </div>
                    {{-- The verdict: one word on a tint of its tone, and how much needs a hand. --}}
                    <div class="dk-prog-meta-verdict">
                        <dt>{{ __('programs.delivery_health') }}</dt>
                        <dd>
                            <p @class(['dk-verdict', 'dk-good' => $verdict === 'on_track', 'dk-warn' => $verdict === 'attention', 'dk-bad' => $verdict === 'at_risk', 'dk-mute' => $verdict === null]) data-program-verdict="{{ $verdict ?? 'none' }}">
                                @if ($verdict === null)
                                    <span>{{ __('programs.verdict_none') }}</span>
                                @else
                                    <strong>{{ match ($verdict) {
                                        'on_track' => __('programs.verdict_on_track'),
                                        'attention' => __('programs.verdict_attention'),
                                        default => __('programs.verdict_at_risk'),
                                    } }}</strong>
                                    <span>
                                        @if ($attention === [])
                                            {{ __('programs.verdict_all_clear') }}
                                        @else
                                            {!! trans_choice('programs.verdict_alarms', $alarms, ['count' => '<bdi>'.$alarms.'</bdi>']) !!}
                                            {!! trans_choice('programs.verdict_warnings', $warnings, ['count' => '<bdi>'.$warnings.'</bdi>']) !!}
                                        @endif
                                    </span>
                                @endif
                            </p>
                        </dd>
                    </div>
                </dl>
            </div>

        </div>
            </x-slot:summary>
        </x-ui.detail-header>
    </div>

    {{-- The stat cards: one card per figure, the number first; a card that leads somewhere is a button. --}}
    <div class="dk-prog-stats" role="group" aria-label="{{ __('programs.delivery_health') }}">
        <div class="dk-prog-stat">
            <span class="dk-prog-stat-k"><x-desk.icon name="folder" />{{ __('programs.figure_active_projects') }}</span>
            <span class="dk-prog-stat-n dk-num">{{ $figures['active'] }}</span>
            <span class="dk-prog-stat-s">{{ trans_choice('programs.figure_of_projects', $figures['projects'], ['count' => $figures['projects']]) }}</span>
        </div>

        <button type="button" @class(['dk-prog-stat', 'dk-bad' => $figures['pastDueTasks'] > 0]) wire:click="$set('tab', 'tasks')" data-program-past-due>
            <span class="dk-prog-stat-k"><x-desk.icon name="check" />{{ __('programs.figure_tasks_past_due') }}</span>
            <span class="dk-prog-stat-n dk-num">{{ $figures['pastDueTasks'] }}</span>
            <span class="dk-prog-stat-s">{{ $figures['mine'] > 0 ? trans_choice('programs.figure_yours', $figures['mine'], ['count' => $figures['mine']]) : trans_choice('programs.figure_open_tasks', $openTaskCount, ['count' => $openTaskCount]) }}</span>
        </button>

        @if ($figures['targets'] !== null)
            <button type="button" class="dk-prog-stat" wire:click="$set('tab', 'results')" data-program-targets>
                <span class="dk-prog-stat-k"><x-desk.icon name="chart" />{{ __('programs.figure_targets_reached') }}</span>
                <span class="dk-prog-stat-n dk-num">{{ $figures['targets']['reached'] }}</span>
                <span class="dk-prog-stat-s">{{ trans_choice('programs.figure_of_targets', $figures['targets']['total'], ['count' => $figures['targets']['total']]) }}</span>
            </button>
        @endif

        @if ($this->lastMonthReports !== null)
            @php
                /* Whoever reads every place's months gets the program's matrix; anyone else the Tracker's Monthly view of that month. */
                $reportsMonth = $this->lastMonthReports['key'];
                $reportsUrl = auth()->user()->can('reports.combined')
                    ? route('reports.monthly-matrix', ['program' => $programId])
                    : route('active-reports.index', ['kind' => 'monthly', 'program' => $programId, 'from' => $reportsMonth, 'to' => $reportsMonth]);
            @endphp
            <a href="{{ $reportsUrl }}" wire:navigate class="dk-prog-stat dk-prog-stat-wide" data-program-reports>
                <span class="dk-prog-stat-k"><x-desk.icon name="file" />{{ __('programs.monthly_reports') }}</span>
                <span class="dk-prog-stat-n dk-num">{{ $this->lastMonthReports['validated'] }}</span>
                <span class="dk-prog-stat-s">{{ $this->lastMonthReports['total'] === 0 ? __('programs.card_month_no_reports', ['month' => $this->lastMonthReports['month']]) : __('programs.card_month_reports', ['month' => $this->lastMonthReports['month'], 'validated' => $this->lastMonthReports['validated'], 'total' => $this->lastMonthReports['total']]) }}</span>
            </a>
        @endif

        @if ($funding !== null)
            <div class="dk-prog-stat dk-prog-stat-wide" data-program-funding>
                <span class="dk-prog-stat-k"><x-desk.icon name="coins" />{{ __('programs.figure_funding_received') }}</span>
                @if ($funding === [])
                    <span class="dk-prog-stat-n dk-num dk-muted">—</span>
                    <span class="dk-prog-stat-s">{{ __('programs.figure_no_funding') }}</span>
                @else
                    <div class="dk-prog-fund">
                        @foreach ($funding as $row)
                            <div class="dk-prog-fund-row" wire:key="program-funding-{{ $row['currency'] }}">
                                <span class="dk-prog-stat-m"><x-ui.money :amount="$row['received']" :currency="$row['currency']" /></span>
                                <span class="dk-prog-bar" aria-hidden="true"><i style="width: {{ $row['committed'] > 0 ? min(100, round($row['received'] / $row['committed'] * 100, 1)) : 0 }}%"></i></span>
                                <span class="dk-prog-stat-s">{{ __('programs.figure_of_committed', ['amount' => number_format($row['committed'], 2), 'currency' => $row['currency']]) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    </div>

    {{-- One bar of tabs; a red dot marks a tab holding something past due. --}}
    @php
        $relationTabs = array_map(fn (array $tabOption): array => $tabOption + [
            'id' => 'program-tab-'.$tabOption['key'],
            'test' => 'program-tab-'.$tabOption['key'],
            'alert_label' => __('programs.tab_has_alerts'),
        ], $this->tabs);
    @endphp
    <x-ui.relation-tabs :tabs="$relationTabs" :active="$tab" wire-target="tab" aria-label="{{ __('programs.connection_views') }}" />

    <div id="program-panel" role="tabpanel" aria-labelledby="program-tab-{{ $tab }}" class="transition-opacity" wire:loading.class="opacity-60" wire:target="tab">
        @if ($tab === 'overview')
            @include('tracking::pages.programs._show-overview')
        @elseif ($tab === 'tasks')
            @include('tracking::pages.programs._show-tasks-tab')
        @elseif ($tab === 'plans')
            @include('tracking::pages.programs._show-plans-tab')
        @else
            @include('tracking::pages.programs._show-results-tab')
        @endif
    </div>

    <x-notes.record :subject="$program" />

    {{-- Activity: folded by default; the browser remembers the choice. --}}
    <section class="dk-prog-fold" x-data="{ open: $persist(false).as('program-activity-open') }" :class="{ 'dk-prog-fold-on': open }" data-record-activity>
        <button type="button" class="dk-prog-fold-h" @click="open = ! open" :aria-expanded="open.toString()" aria-controls="program-activity-body">
            <h2 id="record-activity-heading">{{ __('activity.title') }}</h2>
            <span class="dk-prog-fold-hint" x-text="open ? @js(__('programs.fold_hide')) : @js(__('programs.fold_show'))"></span>
            <x-desk.icon name="chev" class="dk-prog-fold-i" />
        </button>
        <div id="program-activity-body" class="dk-prog-fold-b" x-show="open" x-collapse x-cloak>
            <livewire:activity.timeline :subjects="['program' => [$program->id]]" :limit="3" :step="3" :key="'program-activity-'.$program->id" />
        </div>
    </section>

    <x-tracking::tasks.add-task-modal :open="$showAddTaskModal" test-prefix="new-program-task" />

    <x-ui.modal
        wire:model="showProgramModal"
        size="md"
        :title="__('programs.assign_name', ['name' => $program->name])"
        :description="__('programs.the_program_name_is_managed_in_the_hr_system_link_it_to_a_st')"
        submit="saveProgram"
        close="closeProgramModal"
        :discard-guard="$showProgramModal ? ['fields' => ['strategyId', 'managerId'], 'original' => ['strategyId' => $originalStrategyId, 'managerId' => $originalManagerId]] : null"
    >
        @if ($showProgramModal)
            <div class="grid gap-y-4">
                <x-ui.form-select wire:model="strategyId" :label="__('programs.linked_strategy')" autofocus>
                    <option value="">{{ __('common.not_assigned') }}</option>
                    @foreach ($this->strategyOptions as $strategyOption)
                        <option value="{{ $strategyOption->id }}">{{ $this->strategyLabel($strategyOption) }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-select wire:model="managerId" :label="__('programs.direct_manager')" :help="__('programs.the_assigned_manager_is_the_hr_employee_directly_accountable')" employees>
                    <option value="">{{ __('common.not_assigned') }}</option>
                </x-ui.form-select>
            </div>
        @endif

        <x-slot:actions>
            <x-button type="submit" variant="primary" data-test="save-program-button">{{ __('common.save_changes') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>
</section>
