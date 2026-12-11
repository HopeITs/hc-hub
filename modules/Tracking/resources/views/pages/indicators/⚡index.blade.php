<?php

use Modules\Tracking\Enums\IndicatorMeasure;
use Modules\Tracking\Livewire\Concerns\FiltersByStrategy;
use Modules\Tracking\Livewire\Concerns\Indicators\BuildsIndicatorRows;
use Modules\Tracking\Livewire\Concerns\Indicators\ExportsIndicators;
use Modules\Tracking\Livewire\Concerns\Indicators\InspectsIndicatorChain;
use Modules\Tracking\Livewire\Concerns\Indicators\ManagesIndicatorForm;
use Modules\Tracking\Livewire\Concerns\Indicators\ManagesIndicatorReadings;
use Modules\Tracking\Livewire\Concerns\Indicators\PresentsIndicators;
use Modules\Tracking\Livewire\Concerns\Indicators\SummarisesIndicators;
use Modules\Tracking\Models\Indicator;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Support\Locations\ProjectSuccessor;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::desk'), Title('titles.indicators')] class extends Component {
    use BuildsIndicatorRows;
    use ExportsIndicators;
    use FiltersByStrategy;
    use InspectsIndicatorChain;
    use ManagesIndicatorForm;
    use ManagesIndicatorReadings;
    use PresentsIndicators;
    use SummarisesIndicators;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $result = '';

    #[Url(except: '')]
    public string $measure = '';

    /** One of the ResultType values: the level of the result the indicator measures. */
    #[Url(except: '')]
    public string $level = '';

    #[Url(except: '')]
    public string $program = '';

    /** A donor's name, to keep only the indicators one of its proposals funds. */
    #[Url(except: '')]
    public string $donor = '';

    /** One of the RagStatus values, or '' for every rating including unrated. */
    #[Url(except: '')]
    public string $rag = '';

    /**
     * Narrows the page to the indicators that need a hand.
     *
     * '' shows everything, 'offtrack' the amber and red ones, 'unmeasured'
     * those carrying no reading at all, 'stale' those whose last reading is
     * older than their own frequency, 'untargeted' those with no target to be
     * measured against.
     */
    #[Url(except: '')]
    public string $focus = '';

    #[Locked]
    public ?int $initialIndicatorResultId = null;

    #[Locked]
    public ?int $initialIndicatorLocationId = null;

    #[Locked]
    public bool $openIndicatorEntryOnLoad = false;

    /**
     * A new indicator is added through the library entry dialog of the
     * embedded quick-form, so it is written to the library and attached in
     * one step.
     */
    public function openCreateModal(): void
    {
        Gate::authorize('indicators.create');

        $this->dispatch('add-indicator')->to('indicators.quick-form');
    }

    #[On('indicator-saved')]
    public function refreshAfterIndicatorSaved(): void
    {
        $this->forgetIndicators();
        $this->resetPage();
    }

    /**
     * Deep links from the rest of the chain.
     *
     * `?create=<result id>` opens the indicator form already tied to that
     * statement (the results framework's "Add indicator");
     * `?create=1&location=<row id>` opens it already scoped to that location
     * row (the project page's "New indicator", Y-16); `?inspect=<id>` opens
     * one indicator's chain. Read once here rather than bound with #[Url], so
     * closing the dialog and refreshing does not reopen it.
     *
     * `?create=1&project=<project id>` still works: a saved link is answered
     * by the row that took the project's place (ProjectSuccessor, D-94), the
     * same courtesy Y-05 gave the matrix's `?center=`. Y-18 drops it.
     */
    public function mount(): void
    {
        $create = request()->integer('create');
        $createForLocation = $this->createLocationId();

        if ($create > 0 && Gate::allows('indicators.create')) {
            if ($createForLocation !== null) {
                $this->openIndicatorEntryOnLoad = true;
                $this->initialIndicatorLocationId = $createForLocation;
            } elseif (Result::query()->whereKey($create)->exists()) {
                $this->openIndicatorEntryOnLoad = true;
                $this->initialIndicatorResultId = $create;
            }
        }

        $inspect = request()->integer('inspect');

        if ($inspect > 0 && Indicator::query()->whereKey($inspect)->exists()) {
            $this->openInspectModal($inspect);
        }
    }

    /**
     * The location row a `?create=1` deep link scopes the new indicator to:
     * `?location=<row id>` directly, or the successor row of an old
     * `?project=<project id>` link (D-94). Null when neither is given or the
     * id matches nothing.
     */
    private function createLocationId(): ?int
    {
        $locationId = request()->integer('location');

        if ($locationId > 0) {
            return ProposalLocation::query()->whereKey($locationId)->exists() ? $locationId : null;
        }

        $projectId = request()->integer('project');

        return $projectId > 0 ? app(ProjectSuccessor::class)->rowFor($projectId)?->id : null;
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedResult(): void
    {
        $this->resetPage();
    }

    public function updatedMeasure(): void
    {
        $this->resetPage();
    }

    public function updatedLevel(): void
    {
        $this->resetPage();
    }

    public function updatedProgram(): void
    {
        $this->resetPage();
    }

    public function updatedDonor(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->result = '';
        $this->measure = '';
        $this->level = '';
        $this->program = '';
        $this->donor = '';
        $this->rag = '';
        $this->focus = '';
        $this->clearStrategyFilter();
    }

    /**
     * Toggle one of the attention chips; clicking the active one clears it.
     */
    public function setFocus(string $focus): void
    {
        $this->focus = $this->focus === $focus ? '' : $focus;
        $this->resetPage();
    }

    /**
     * Toggle the rating filter from the distribution bar or its legend.
     */
    public function setRag(string $rag): void
    {
        $this->rag = $this->rag === $rag ? '' : $rag;
        $this->resetPage();
    }

    /**
     * Drop every cached read after a write, so the same request re-renders the
     * figures it just changed rather than the ones it read at the top.
     */
    protected function forgetIndicators(): void
    {
        foreach (['allIndicators', 'rows', 'donorOptions', 'filteredRows', 'pagedRows', 'overview', 'focusCounts', 'inspected', 'inspectedReadings'] as $property) {
            unset($this->{$property});
        }
    }
};
?>

@php
    use Modules\Tracking\Enums\ResultType;

    $filtersAreActive = $search !== '' || $result !== '' || $measure !== '' || $level !== '' || $program !== '' || $donor !== '' || $rag !== '' || $focus !== '' || $this->strategyFilter !== null;
    $overview = $this->overview;
    $paged = $this->pagedRows;
    $focusCounts = $this->focusCounts;

    // One fixed visual identity for Impact/Outcome/Output app-wide; see
    // .ai/rules/components-ui.md. Copied, never reinvented.
    $levelMarks = [
        ResultType::Impact->value => 'bg-secondary-dark ring-secondary-dark dark:bg-ink dark:ring-ink',
        ResultType::Outcome->value => 'bg-primary ring-primary',
        ResultType::Output->value => 'bg-board ring-secondary-light',
        ResultType::Activity->value => 'bg-transparent ring-secondary-medium dark:ring-ink-muted',
        ResultType::CrossCutting->value => 'bg-secondary-light ring-secondary-light dark:bg-ink-muted dark:ring-ink-muted',
    ];
@endphp

<x-desk.register class="@container/directory" heading-id="indicator-directory-heading" :title="__('common.indicators')" :count="$overview['indicators']">
    
        <x-slot:filters>
            <x-ui.filter-bar
                :moreActive="collect([$donor, $result, $measure, $level])->filter(fn ($value) => $value !== '')->count()"
                :chips="[
                    ['label' => __('indicators.search_indicators'), 'value' => $search, 'clear' => 'search'],
                    ['label' => __('common.program'), 'value' => $program === 'none' ? __('common.unassigned') : (string) ($this->programOptions->firstWhere('id', (int) $program)?->name ?? ''), 'clear' => 'program'],
                    ['label' => __('common.donor'), 'value' => $donor, 'clear' => 'donor'],
                    ['label' => __('indicators.result'), 'value' => (string) Str::limit($this->resultOptions->firstWhere('id', (int) $result)?->statement ?? '', 50), 'clear' => 'result'],
                    ['label' => __('indicators.level'), 'value' => ResultType::tryFrom($level)?->label() ?? '', 'clear' => 'level'],
                    ['label' => __('indicators.measure'), 'value' => IndicatorMeasure::tryFrom($measure)?->label() ?? '', 'clear' => 'measure'],
                ]"
            >
                <x-slot:search>
                    <x-desk.register-search :label="__('indicators.search_indicators')" :placeholder="__('indicators.indicator_or_result_statement')" wire:model.live.debounce.300ms="search" />
                </x-slot:search>

                <x-desk.strategy-chip :strategy="$this->strategyFilter" />

                <x-ui.header-filter-select :label="__('common.program')" wire:model.live="program" :value="$program">
                    <option value="">{{ __('common.all_programs') }}</option>
                    <option value="none">{{ __('common.unassigned') }}</option>
                    @foreach ($this->programOptions as $programOption)
                        <option value="{{ $programOption->id }}">{{ $programOption->name }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-slot:more>
                    <x-ui.header-filter-select :label="__('common.donor')" wire:model.live="donor" :value="$donor">
                        <option value="">{{ __('common.all_donors') }}</option>
                        @foreach ($this->donorOptions as $donorOption)
                            <option value="{{ $donorOption }}">{{ $donorOption }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('indicators.result')" wire:model.live="result" :value="$result">
                        <option value="">{{ __('indicators.all_results') }}</option>
                        @foreach ($this->resultOptions as $resultOption)
                            <option value="{{ $resultOption->id }}">{{ Str::limit($resultOption->statement, 50) }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('indicators.level')" wire:model.live="level" :value="$level" data-test="indicator-level-filter">
                        <option value="">{{ __('indicators.all_levels') }}</option>
                        @foreach (ResultType::cases() as $levelCase)
                            <option value="{{ $levelCase->value }}">{{ $levelCase->label() }}</option>
                        @endforeach
                    </x-ui.header-filter-select>

                    <x-ui.header-filter-select :label="__('indicators.measure')" wire:model.live="measure" :value="$measure">
                        <option value="">{{ __('indicators.all_measures') }}</option>
                        @foreach (IndicatorMeasure::cases() as $measureCase)
                            <option value="{{ $measureCase->value }}">{{ $measureCase->label() }}</option>
                        @endforeach
                    </x-ui.header-filter-select>
                </x-slot:more>
            </x-ui.filter-bar>
        </x-slot:filters>

        <x-slot:actions>
            <x-button variant="quiet" icon="arrow-down-tray" class="min-h-11 max-sm:h-11! self-end touch-manipulation @sm/directory:min-h-10" wire:click="exportIndicators" data-test="export-indicators-button">
                {{ __('indicators.export_csv') }}
            </x-button>
            @can('indicators.create')<x-button variant="primary" icon="plus" class="min-h-11 max-sm:h-11! self-end touch-manipulation @sm/directory:min-h-10" wire:click="openCreateModal" data-test="create-indicator-button" data-quick-create>
                {{ __('indicators.add_indicator') }}
            </x-button>@endcan
        </x-slot:actions>
    
    @include('tracking::pages.indicators._index-focus-bar')

    <div class="relative" wire:loading.delay.attr="aria-busy" wire:target="search,program,donor,result,level,measure,rag,focus,clearFilters,gotoPage,nextPage,previousPage" data-loading-region>
    @if ($paged->isEmpty())
        <x-card flush>
            <x-center-empty-state
                icon="chart-bar"
                :title="$filtersAreActive ? __('indicators.no_matching_indicators') : __('indicators.no_indicators_yet')"
                :description="$filtersAreActive ? __('common.change_the_search_or_filters_and_try_again') : __('indicators.add_the_first_indicator_against_a_result')"
            >
                <x-slot:action>
                    @if ($filtersAreActive || auth()->user()->can('indicators.create'))<x-button variant="primary" :icon="$filtersAreActive ? 'arrow-path' : 'plus'" wire:click="{{ $filtersAreActive ? 'clearFilters' : 'openCreateModal' }}">
                        {{ $filtersAreActive ? __('common.reset_filters') : __('indicators.add_indicator') }}
                    </x-button>@endif
                </x-slot:action>
            </x-center-empty-state>
        </x-card>
    @else
        @include('tracking::pages.indicators._index-list')
    @endif
        {{-- Loading recipe (x-ui.skeleton): after the delay a skeleton covers the stale list, so the page never shifts. --}}
        <div class="hidden" wire:loading.delay.class.remove="hidden" wire:target="search,program,donor,result,level,measure,rag,focus,clearFilters,gotoPage,nextPage,previousPage">
            <x-ui.skeleton variant="row" :count="4" class="absolute inset-0 z-10 overflow-hidden rounded-xl bg-ground/90 p-4 dark:bg-surface-1/90" />
        </div>
    </div>

    @include('tracking::pages.indicators._index-inspect-modal')

    @include('tracking::pages.indicators._index-form-modal')
    <livewire:indicators.quick-form :initial-result-id="$initialIndicatorResultId" :initial-location-id="$initialIndicatorLocationId" :open-on-load="$openIndicatorEntryOnLoad" />

    @include('tracking::pages.indicators._index-reading-modal')
</x-desk.register>
