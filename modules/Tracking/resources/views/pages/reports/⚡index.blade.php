<?php

use App\Support\Like;
use Modules\Tracking\Enums\ReportStatus;
use Modules\Tracking\Livewire\Concerns\FiltersByStrategy;
use Modules\Tracking\Livewire\Concerns\ManagesReportForm;
use Modules\Tracking\Livewire\Concerns\Reports\ReadsReportPortfolio;
use Modules\Tracking\Models\AnnualPlan;
use Modules\Tracking\Models\PlanIndicator;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\Report;
use Modules\Core\Models\User;
use App\Notifications\UnreadSubjects;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::desk'), Title('titles.reports')] class extends Component {
    use FiltersByStrategy;
    use ManagesReportForm;
    use ReadsReportPortfolio;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $seenByMeal = '';

    #[Url(except: '')]
    public string $author = '';

    /**
     * The location row the feed is narrowed to (Y-16, D-93), or `none` for
     * targets committed organisation-wide. A saved `?project=<id>` link is
     * answered by the row that took that project over (D-94); Y-18 drops that.
     */
    #[Url(except: '')]
    public string $location = '';

    /**
     * Narrows the feed to one target. Set by the "Record a report" and report
     * trail links on the targets page, so it shows as a removable chip.
     */
    #[Url(except: '')]
    public string $target = '';

    /** '1' narrows the feed to drafts past the date they cover. */
    #[Url(except: '')]
    public string $overdue = '';

    /** attention | progress | approved: the three plain answers at the top of the page. */
    #[Url(except: '')]
    public string $focus = '';

    /**
     * Read only by ReadsReportPortfolio, which still answers `insights()`.
     * The register has one shape now: its Board, Calendar and Portfolio views
     * moved to Active Reports (M-02) and their URLs redirect there.
     */
    public string $view = 'list';

    /**
     * `?create=1` (with `?target=`) opens the form already tied to a target —
     * the "Record a report" step from the targets page and the indicator
     * chain. `?edit=<id>` opens a draft for editing.
     */
    public function mount(): void
    {
        // The retired Board, Calendar and Portfolio views land on Active Reports, keeping the search.
        if (in_array(request()->query('view'), ['board', 'calendar', 'portfolio'], true)) {
            $search = request()->query('search');

            $this->redirectRoute('active-reports.index', is_string($search) && $search !== '' ? ['search' => $search] : []);

            return;
        }

        if (request()->boolean('create') && Gate::allows('create', Report::class)) {
            $this->openCreateModal($this->target === '' ? null : (int) $this->target);
        }

        $edit = request()->integer('edit');
        $editing = $edit > 0 ? Report::query()->find($edit) : null;

        // A deep link only opens someone else's draft for its author; anyone
        // else lands on the list.
        if ($editing !== null && (! $editing->isEditable() || Gate::allows('update', $editing))) {
            $this->openEditModal($edit);
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedSeenByMeal(): void
    {
        $this->resetPage();
    }

    public function updatedAuthor(): void
    {
        $this->resetPage();
    }

    public function updatedLocation(): void
    {
        $this->resetPage();
    }

    public function setFocus(string $focus): void
    {
        $this->focus = $this->focus === $focus || ! in_array($focus, ['attention', 'progress', 'approved'], true) ? '' : $focus;
        $this->resetPage();
    }

    public function toggleOverdue(): void
    {
        $this->overdue = $this->overdue === '' ? '1' : '';
        $this->resetPage();
    }

    public function clearTarget(): void
    {
        $this->target = '';
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->status = '';
        $this->seenByMeal = '';
        $this->author = '';
        $this->location = '';
        $this->target = '';
        $this->overdue = '';
        $this->focus = '';
        $this->clearStrategyFilter();
    }

    /**
     * Reports matching the search, author, project and target filters only.
     *
     * Status, MEAL visibility and the overdue chip are deliberately left off
     * this base query: it is shared by the paginated list (which applies them)
     * and the portfolio pulse (which counts every status and both MEAL states
     * side by side, so the strip stays a full breakdown rather than shrinking
     * to whichever status is currently selected).
     *
     * @return Builder<Report>
     */
    private function scopedReports(): Builder
    {
        $search = trim($this->search);

        return Report::query()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(Like::everyWord($search, fn ($query, string $word) => $query
                    ->where(Like::word('narrative_report_notes', $word))
                    ->orWhereHas('planIndicator.indicator', Like::word('name', $word))
                    ->orWhereHas('planIndicator.project', Like::word('name', $word))));
            })
            ->when($this->author !== '', fn ($query) => $query->where('user_id', (int) $this->author))
            ->when($this->location === 'none', fn ($query) => $query->whereHas('planIndicator', fn ($query) => $query->whereNull('proposal_location_id')))
            ->when($this->location !== '' && $this->location !== 'none', fn ($query) => $query
                ->whereHas('planIndicator', fn ($query) => $query->where('proposal_location_id', (int) $this->location)))
            ->when($this->target !== '', fn ($query) => $query->where('plan_indicator_id', (int) $this->target))
            ->when($this->strategyFilter !== null, fn ($query) => $query
                ->whereHas('planIndicator', fn ($query) => $this->whereInStrategy($query, 'plan_indicators.project_id')));
    }

    /**
     * scopedReports() with the status, MEAL and overdue filters applied: what
     * the list and the portfolio actually show.
     *
     * @return Builder<Report>
     */
    private function visibleReports(bool $withFocus = true): Builder
    {
        return $this->scopedReports()
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->seenByMeal === 'seen', fn ($query) => $query->where('is_seen_by_meal', true))
            ->when($this->seenByMeal === 'unseen', fn ($query) => $query->where('is_seen_by_meal', false))
            ->when($this->overdue !== '', fn ($query) => $query->overdue())
            ->when($withFocus && $this->focus === 'attention', fn ($query) => $query->where(fn ($query) => $query
                ->where(fn ($late) => $late->overdue())
                ->orWhere('status', ReportStatus::Reviewed->value)))
            ->when($withFocus && $this->focus === 'progress', fn ($query) => $query
                ->where('status', ReportStatus::Draft->value)
                ->whereDate('planned_date', '>=', today()))
            ->when($withFocus && $this->focus === 'approved', fn ($query) => $query->where('status', ReportStatus::Approved->value));
    }

    /**
     * How many reports sit under each headline button. Disjoint and exhaustive
     * (a draft is late or in progress, a reviewed report is waiting, the rest is
     * approved), and read under every filter except the button itself, so a
     * click shows exactly that many.
     *
     * @return array{attention: int, progress: int, approved: int, total: int}
     */
    #[Computed]
    public function focusCounts(): array
    {
        $row = $this->visibleReports(withFocus: false)
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw("coalesce(sum(case when status = 'approved' then 1 else 0 end), 0) as approved")
            ->selectRaw("coalesce(sum(case when status = 'reviewed' or (status = 'draft' and date(planned_date) < ?) then 1 else 0 end), 0) as attention", [today()->toDateString()])
            ->first();

        $total = (int) $row->total;
        $approved = (int) $row->approved;
        $attention = (int) $row->attention;

        return ['attention' => $attention, 'progress' => $total - $approved - $attention, 'approved' => $approved, 'total' => $total];
    }

    /**
     * The target each report is filed against, with everything reported on it
     * — not just the rows on this page — so its achievement is the target's
     * own, by PlanIndicator::achievedValue(), the rule every page shares.
     *
     * @return array<int, mixed>
     */
    private function targetRelations(): array
    {
        return [
            'planIndicator:id,indicator_id,target,period,source_type,source_id,project_id,proposal_location_id',
            'planIndicator.indicator:id,name,measure,unit',
            'planIndicator.location',
            'planIndicator.location.city',
            'planIndicator.location.program',
            'planIndicator.location.centers',
            'planIndicator.reports:id,plan_indicator_id,status,planned_date,value',
            'planIndicator.source' => fn (MorphTo $morphTo) => $morphTo->morphWith([AnnualPlan::class => [], Proposal::class => []]),
        ];
    }

    /**
     * Records with unread notifications for me, for the row dots.
     *
     * @return list<int>
     */
    #[Computed]
    public function unreadIds(): array
    {
        return app(UnreadSubjects::class)->ids(auth()->user(), 'report');
    }

    /** @return LengthAwarePaginator<int, Report> */
    #[Computed]
    public function reports(): LengthAwarePaginator
    {
        return $this->visibleReports()
            ->select(['id', 'plan_indicator_id', 'user_id', 'status', 'planned_date', 'value', 'submit_date', 'is_seen_by_meal', 'monthly_report_id'])
            ->with([...$this->targetRelations(), 'user:id,email,employee_id', 'monthlyReport:id,slug'])
            ->withCount('files')
            // Late drafts, then reports waiting for approval, then other drafts, then approved.
            ->orderByRaw("case when status = 'draft' and date(planned_date) < ? then 0 when status = 'reviewed' then 1 when status = 'draft' then 2 else 3 end", [today()->toDateString()])
            ->orderByDesc('planned_date')
            ->orderByDesc('id')
            ->paginate(15);
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function authorOptions(): Collection
    {
        return User::query()->select(['id', 'email'])->orderByName()->get();
    }

    /**
     * The location rows some target is committed at (Y-16).
     *
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function locationOptions(): array
    {
        $rows = ProposalLocation::query()
            ->whereIn('id', PlanIndicator::query()->select('proposal_location_id')->whereNotNull('proposal_location_id'))
            ->with(['proposal:id,name', 'city', 'program', 'centers'])
            ->get();

        return $rows
            ->sortBy(fn (ProposalLocation $row): string => ($row->proposal->name ?? '').' '.$row->label())
            ->map(fn (ProposalLocation $row): array => ['id' => $row->id, 'label' => ($row->proposal->name ?? '').' · '.$row->label()])
            ->values()
            ->all();
    }

    protected function reportSaved(Report $report, bool $isCreate): void
    {
        $this->resetPage();
    }

    protected function reportDeleted(): void
    {
        $this->resetPage();
    }
};
?>

@php
    $filtersAreActive = $search !== '' || $status !== '' || $seenByMeal !== '' || $author !== '' || $location !== '' || $target !== '' || $overdue !== '' || $focus !== '' || $this->strategyFilter !== null;
    $focusCounts = $this->focusCounts;
    $insights = ['total' => $focusCounts['total']];

    // A badly missed target is 'critical' (the brand red), not 'warn': this
    // app's tone vocabulary already reserves red for exactly that signal
    // (see ui/stat-tile, ui/progress-ring), and a missed target is the one
    // thing here a projects/fundraising manager most needs to see at a glance.
    $achievementTone = fn (?int $value): string => match (true) {
        $value === null => 'neutral',
        $value >= 90 => 'good',
        $value < 50 => 'critical',
        default => 'neutral',
    };

    $achievementTextClass = fn (?int $value): string => match ($achievementTone($value)) {
        'good' => 'text-status-good',
        'critical' => 'text-primary dark:text-brand-text',
        default => 'text-secondary-dark dark:text-ink',
    };

    $achievementBarClass = fn (?int $value): string => match ($achievementTone($value)) {
        'good' => 'bg-status-good',
        'critical' => 'bg-primary dark:bg-status-critical',
        default => 'bg-secondary-dark dark:bg-ink-muted',
    };

    $achievementBadgeClass = fn (?int $value): string => match ($achievementTone($value)) {
        'good' => 'bg-status-good-soft text-status-good',
        'critical' => 'bg-status-critical-soft text-primary dark:text-brand-text',
        default => 'bg-secondary-soft text-secondary-dark dark:bg-surface-2 dark:text-ink',
    };

    // Where the target was committed: the plan year or the proposal's name, not just its kind.
    $sourceLabel = fn (Modules\Tracking\Models\PlanIndicator $planIndicator): string => match (true) {
        $planIndicator->source instanceof Modules\Tracking\Models\AnnualPlan => __('common.fy_year', ['year' => $planIndicator->source->year]),
        $planIndicator->source instanceof Modules\Tracking\Models\Proposal => $planIndicator->source->name,
        default => __('targets.source_no_longer_available'),
    };

    $formatFigure = fn (float $value): string => number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    $unitOf = fn (Modules\Tracking\Models\PlanIndicator $planIndicator): string => $planIndicator->indicator->measure === Modules\Tracking\Enums\IndicatorMeasure::Percentage ? '%' : '';

    // A tiny inline sparkline: values normalised into a fixed 100x28 box, no
    // axes or chrome. Fewer than two points has no line to draw.
    $sparklinePoints = function (array $values): ?string {
        if (count($values) < 2) {
            return null;
        }

        $min = min($values);
        $max = max($values);
        $range = $max - $min;
        $step = 100 / (count($values) - 1);

        return collect($values)
            ->map(fn (float $value, int $index): string => round($index * $step, 1).','.round($range > 0 ? 28 - (($value - $min) / $range) * 28 : 14, 1))
            ->implode(' ');
    };

@endphp

<x-desk.register
    class="@container/directory"
    heading-id="report-directory-heading"
    :title="__('common.reports')"
    :count="$insights['total']"
>
    <x-slot:actions>
            @can('create', Modules\Tracking\Models\Report::class)
                <x-button variant="primary" icon="plus" class="min-h-11 self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-report-button" data-quick-create>{{ __('reports.record_report') }}</x-button>
            @endcan
        </x-slot:actions>
    <x-slot:search>
        <x-desk.register-search :label="__('reports.search_reports')" :placeholder="__('reports.indicator_or_narrative')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>
    <x-slot:filters>
            <x-desk.strategy-chip :strategy="$this->strategyFilter" />

            <x-ui.header-filter-select :label="__('common.project')" wire:model.live="location" :value="$location">
                <option value="">{{ __('targets.any_project') }}</option>
                <option value="none">{{ __('common.organisation_wide') }}</option>
                @foreach ($this->locationOptions as $locationOption)
                    <option value="{{ $locationOption['id'] }}" dir="auto">{{ $locationOption['label'] }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <div class="contents" x-data="{ open: @js($author !== '' || $seenByMeal !== '') }">
                <x-button :loading="false" variant="outline" icon="adjustments-horizontal" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" data-test="more-filters-button">{{ __('reports.more_filters') }}</x-button>

                <div class="contents" x-show="open" x-cloak>
                    <x-ui.header-filter-select :label="__('reports.reported_by')" wire:model.live="author" :value="$author">
                        <option value="">{{ __('common.anyone') }}</option>
                        @foreach ($this->authorOptions as $authorOption)
                            <option value="{{ $authorOption->id }}">{{ $authorOption->name }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('reports.meal_review')" wire:model.live="seenByMeal" :value="$seenByMeal">
                        <option value="">{{ __('reports.any') }}</option>
                        <option value="seen">{{ __('reports.seen_by_meal') }}</option>
                        <option value="unseen">{{ __('reports.not_yet_seen') }}</option>
                    </x-ui.header-filter-select>
                </div>
            </div>
        </x-slot:filters>

    @include('tracking::pages.reports._index-focus-bar')


    @if ($this->scopedTargetLabel !== null)
        <div class="flex flex-wrap items-center gap-2">
            <x-button variant="outline" size="sm" class="max-w-full rounded-full" wire:click="clearTarget" data-test="target-scope-chip">
                <flux:icon.flag variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                <span class="truncate">{{ $this->scopedTargetLabel }}</span>
                <flux:icon.x-mark variant="micro" class="size-3.5 shrink-0" aria-hidden="true" />
                <span class="sr-only">{{ __('common.reset_filters') }}</span>
            </x-button>
            @can('create', Modules\Tracking\Models\Report::class)
                <x-button variant="quiet" size="sm" icon="plus" wire:click="openCreateModal({{ (int) $target }})">{{ __('reports.record_another_for_this_target') }}</x-button>
            @endcan
        </div>
    @endif

    <div class="relative" wire:loading.delay.attr="aria-busy" wire:target="search,status,seenByMeal,author,project,target,overdue,focus,view,clearFilters,gotoPage,nextPage,previousPage" data-loading-region>
    @include('tracking::pages.reports._index-list')
        {{-- Loading recipe (x-ui.skeleton): after the delay a skeleton covers the stale list, so the page never shifts. --}}
        <div class="hidden" wire:loading.delay.class.remove="hidden" wire:target="search,status,seenByMeal,author,project,target,overdue,focus,view,clearFilters,gotoPage,nextPage,previousPage">
            <x-ui.skeleton variant="row" :count="4" class="absolute inset-0 z-10 overflow-hidden rounded-xl bg-ground/90 p-4 dark:bg-surface-1/90" />
        </div>
    </div>

    <x-tracking::reports.form-modal
        :open="$showReportModal"
        :editing="$editingReportId !== null"
        :target-options="$showReportModal ? $this->targetOptions : []"
        :form-target="$showReportModal ? $this->formTarget : null"
        :window="$showReportModal ? $this->formWindow() : null"
        :ratio="$showReportModal ? $this->formRatio() : null"
        :ratio-preview="$showReportModal ? $this->ratioPreview() : null"
    />
</x-desk.register>
