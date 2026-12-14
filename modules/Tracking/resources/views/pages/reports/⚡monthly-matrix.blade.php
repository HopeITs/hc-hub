<?php

use Modules\Tracking\Livewire\Concerns\Reports\BuildsMatrixActivities;
use Modules\Tracking\Livewire\Concerns\Reports\BuildsMatrixBreakdowns;
use Modules\Tracking\Livewire\Concerns\Reports\BuildsMonthlyMatrix;
use Modules\Tracking\Livewire\Concerns\Reports\ExportsMonthlyMatrix;
use Modules\Tracking\Livewire\Concerns\Reports\GroupsMonthlyMatrix;
use Modules\Tracking\Livewire\Concerns\Reports\ReadsMatrixProgress;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts::desk'), Title('titles.monthly_matrix')] class extends Component {
    use BuildsMatrixActivities;
    use BuildsMatrixBreakdowns;
    use BuildsMonthlyMatrix;
    use ExportsMonthlyMatrix;
    use GroupsMonthlyMatrix;
    use ReadsMatrixProgress;
    use WithPagination;

    #[Url(except: '')]
    public string $proposal = '';

    #[Url(except: '')]
    public string $donor = '';

    /** A place: 'c{hrCenterId}', 'field-{cityId}' (Field work) or 'unset' (Center not set). */
    #[Url(except: '')]
    public string $center = '';

    #[Url(except: '')]
    public string $city = '';

    #[Url(except: '')]
    public string $program = '';

    /** A library indicator id. */
    #[Url(except: '')]
    public string $indicator = '';

    #[Url(except: '')]
    public string $pillar = '';

    /** The first month shown, 'Y-m'. */
    #[Url(except: '')]
    public string $from = '';

    /** The last month shown, 'Y-m'. */
    #[Url(except: '')]
    public string $to = '';

    /** Legacy: a calendar year, or a grant year of the one filtered proposal; translated to from/to on mount. */
    #[Url(except: '')]
    public string $year = '';

    /** Only the places the viewer's MEAL coverage names. */
    #[Url(except: false)]
    public bool $mine = false;

    /** 'rows' (one row per center) or 'grouped' (one row per indicator). */
    #[Url(except: 'rows')]
    public string $view = 'rows';

    /** 'matrix' or 'activities'. */
    #[Url(except: 'matrix')]
    public string $tab = 'matrix';

    #[Url(except: false)]
    public bool $pwd = false;

    /** 'missing', 'waiting' or 'current': the focus button pressed, '' for all. */
    #[Url(except: '')]
    public string $focus = '';

    /** @var list<string> the filters in the order the viewer applied them (emptyReason) */
    #[Locked]
    public array $filterOrder = [];

    public function mount(): void
    {
        $this->translateLegacyFilters();

        if ($this->from === '' && $this->to === '') {
            $this->setThisYearWindow();
        }

        $this->checkWindow();
    }

    public function updated(string $property): void
    {
        $name = in_array($property, ['from', 'to'], true) ? 'window' : $property;

        if (in_array($name, ['proposal', 'donor', 'city', 'program', 'center', 'indicator', 'pillar', 'window'], true)) {
            $this->filterOrder = [...array_values(array_diff($this->filterOrder, [$name])), $name];
        }

        if ($name === 'window') {
            $this->checkWindow();
        }

        $this->resetPage();
    }

    /** A center pre-selects its city. */
    public function updatedCenter(string $value): void
    {
        $cityId = $this->cityOfCenter($value);

        if ($cityId !== null) {
            $this->city = (string) $cityId;
        }
    }

    /** A city narrows the centers: a center elsewhere is cleared. */
    public function updatedCity(string $value): void
    {
        $centerCity = $this->cityOfCenter($this->center);

        if ($value !== '' && $centerCity !== null && (string) $centerCity !== $value) {
            $this->center = '';
        }
    }

    public function toggleMine(): void
    {
        $this->mine = ! $this->mine;
        $this->filterOrder = [...array_values(array_diff($this->filterOrder, ['mine'])), 'mine'];
        $this->resetPage();
    }

    /** January → December of this year. */
    public function thisYear(): void
    {
        $this->setThisYearWindow();
        $this->checkWindow();
        $this->resetPage();
    }

    /** The one filtered proposal's period: actual (else planned) begin → effective end. */
    public function wholeGrant(): void
    {
        $period = $this->proposalPeriod;

        if ($period === null) {
            return;
        }

        $this->from = $period['begin']->format('Y-m');
        $this->to = $period['end']->format('Y-m');
        $this->checkWindow();
        $this->resetPage();
    }

    public function setFocus(string $focus): void
    {
        $this->focus = $this->focus === $focus ? '' : $focus;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['proposal', 'donor', 'center', 'city', 'program', 'indicator', 'pillar', 'year', 'mine', 'focus', 'filterOrder', 'search']);
        $this->setThisYearWindow();
        $this->checkWindow();
        $this->resetPage();
    }
};
?>

@php
    $onActivities = $this->resolvedTab === 'activities';
    $board = $onActivities ? $this->activityBoard : null;
    $matrix = $onActivities ? null : $this->matrix;
    $paged = $onActivities ? null : $this->pagedRows;
    $extraction = $this->extractionFilter;
    $windowMonths = $this->months;
    $monthFormat = __('formats.month_year');
    $filtersAreActive = $proposal !== '' || $donor !== '' || $center !== '' || $city !== '' || $program !== '' || $indicator !== '' || $pillar !== '' || $from !== '' || $to !== '' || $mine || $this->resolvedFocus !== '';
    $moreFiltersAreActive = $donor !== '' || $indicator !== '' || $pillar !== '' || $mine;
    $centerValue = match (true) {
        $extraction->centerId !== null => 'c'.$extraction->centerId,
        $extraction->cityWide, $extraction->centerUnset => $center,
        default => '',
    };
    $filterLabels = [
        'proposal' => __('reports.matrix.proposal'),
        'donor' => __('reports.matrix.donor'),
        'center' => __('reports.matrix.center'),
        'city' => __('reports.matrix.city'),
        'program' => __('reports.matrix.program'),
        'indicator' => __('reports.matrix.indicator'),
        'pillar' => __('reports.matrix.pillar'),
        'from' => __('reports.matrix.window'),
        'to' => __('reports.matrix.window'),
        'window' => __('reports.matrix.window'),
        'mine' => __('reports.matrix.my_projects'),
    ];
@endphp

<x-desk.register class="@container/directory" heading-id="monthly-matrix-heading" :title="__('titles.monthly_matrix')" :count="$onActivities ? $board['count'] : $paged->total()"
    >
        @unless ($onActivities)
            <x-slot:search>
                <x-desk.register-search wire:model.live.debounce.300ms="search" :label="__('reports.matrix.search_label')" :placeholder="__('reports.matrix.search_label')" data-test="matrix-search" />
            </x-slot:search>
        @endunless

        <x-slot:filters>
            <div class="contents" data-matrix-filters>
                <x-ui.header-filter-select :label="__('reports.matrix.proposal')" wire:model.live="proposal" :value="(string) ($extraction->proposalId ?? '')">
                    <option value="">{{ __('reports.matrix.all_proposals') }}</option>
                    @foreach ($this->proposalOptions as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select :label="__('reports.matrix.city')" wire:model.live="city" :value="(string) ($extraction->cityId ?? '')">
                    <option value="">{{ __('reports.matrix.all_cities') }}</option>
                    @foreach ($this->cityOptions as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select :label="__('reports.matrix.program')" wire:model.live="program" :value="(string) ($extraction->programId ?? '')">
                    <option value="">{{ __('reports.matrix.all_programs') }}</option>
                    @foreach ($this->programOptions as $option)
                        <option value="{{ $option->id }}">{{ $option->name }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <x-ui.header-filter-select :label="__('reports.matrix.center')" wire:model.live="center" :value="$centerValue">
                    <option value="">{{ __('reports.matrix.all_centers') }}</option>
                    @foreach ($this->centerOptions as $option)
                        <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                    @endforeach
                </x-ui.header-filter-select>

                <div class="mm-period" data-matrix-from>
                    <div @class(['mm-period-box', 'mm-period-invalid' => $errors->has('from')])>
                        <flux:icon.calendar variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                        <label for="matrix-from" class="sr-only">{{ __('reports.matrix.from') }}</label>
                        <input id="matrix-from" type="month" wire:model.live="from" dir="ltr" @error('from') aria-invalid="true" aria-describedby="matrix-from-error" @enderror />
                        <span class="mm-period-sep" aria-hidden="true">→</span>
                        <label for="matrix-to" class="sr-only">{{ __('reports.matrix.to') }}</label>
                        <input id="matrix-to" type="month" wire:model.live="to" dir="ltr" data-matrix-to />
                    </div>
                    @error('from')
                        <p id="matrix-from-error" class="mm-period-error" data-matrix-from-error>
                            <flux:icon.exclamation-triangle variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                            <span>{{ $message }}</span>
                        </p>
                    @enderror
                </div>

                <div class="contents" x-data="{ open: @js($moreFiltersAreActive) }">
                    <div class="mm-more">
                        <x-button :loading="false" variant="outline" icon="adjustments-horizontal" class="touch-manipulation" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="matrix-more-filters" data-test="more-filters-button">{{ __('reports.matrix.more_filters') }}</x-button>
                    </div>

                    <div id="matrix-more-filters" class="contents" x-show="open" x-cloak data-matrix-more-filters data-test="matrix-more-filters">
                        <x-ui.header-filter-select :label="__('reports.matrix.donor')" wire:model.live="donor" :value="(string) ($extraction->donorId ?? '')">
                            <option value="">{{ __('reports.matrix.all_donors') }}</option>
                            @foreach ($this->donorOptions as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </x-ui.header-filter-select>

                        @unless ($onActivities)
                            <x-ui.header-filter-select :label="__('reports.matrix.indicator')" wire:model.live="indicator" :value="(string) ($extraction->indicatorId ?? '')">
                                <option value="">{{ __('reports.matrix.all_indicators') }}</option>
                                @foreach ($this->indicatorOptions as $option)
                                    <option value="{{ $option->id }}">{{ $option->code }} · {{ app()->getLocale() === 'ar' ? $option->name_ar : ($option->name_en ?? $option->name_ar) }}</option>
                                @endforeach
                            </x-ui.header-filter-select>
                        @endunless

                        <x-ui.header-filter-select :label="__('reports.matrix.pillar')" wire:model.live="pillar" :value="(string) ($extraction->pillarId ?? '')">
                            <option value="">{{ __('reports.matrix.all_pillars') }}</option>
                            @foreach ($this->pillarOptions as $option)
                                <option value="{{ $option->id }}">{{ app()->getLocale() === 'ar' ? $option->name_ar : ($option->name_en ?? $option->name_ar) }}</option>
                            @endforeach
                        </x-ui.header-filter-select>

                        <div class="mm-more">
                            <x-button variant="quiet" icon="user" class="touch-manipulation" wire:click="toggleMine" aria-pressed="{{ $mine ? 'true' : 'false' }}" data-test="matrix-mine">
                                @if ($mine)<flux:icon.check variant="micro" class="size-4" aria-hidden="true" />@endif
                                {{ __('reports.matrix.my_projects') }}
                            </x-button>
                        </div>
                    </div>
                </div>
            </div>
        </x-slot:filters>

        <x-slot:actions>
            <x-button variant="quiet" icon="calendar" class="min-h-11 touch-manipulation" wire:click="thisYear" data-test="matrix-this-year">
                {{ __('reports.matrix.this_year') }}
            </x-button>
            @if ($this->hasWholeGrant)
                <x-button variant="quiet" icon="calendar-days" class="min-h-11 touch-manipulation" wire:click="wholeGrant" data-test="matrix-whole-grant">
                    {{ __('reports.matrix.whole_grant') }}
                </x-button>
            @endif
            <span data-matrix-export>
                <x-button variant="outline" icon="arrow-down-tray" wire:click="exportCsv" target="exportCsv" data-test="export-csv">
                    <span wire:loading.remove wire:target="exportCsv">{{ __('reports.matrix.export_csv') }}</span>
                    <span wire:loading wire:target="exportCsv">{{ __('reports.matrix.exporting') }}</span>
                </x-button>
                <x-button variant="outline" icon="table-cells" wire:click="exportExcel" wire:loading.attr="disabled" wire:target="exportExcel" data-test="export-excel">
                    <span wire:loading.remove wire:target="exportExcel">{{ __('reports.matrix.export_excel') }}</span>
                    <span wire:loading wire:target="exportExcel">{{ __('reports.matrix.exporting') }}</span>
                </x-button>
                <x-button variant="outline" icon="document-text" wire:click="exportPdf" wire:loading.attr="disabled" wire:target="exportPdf" data-test="export-pdf">
                    <span wire:loading.remove wire:target="exportPdf">{{ __('reports.matrix.export_pdf') }}</span>
                    <span wire:loading wire:target="exportPdf">{{ __('reports.matrix.exporting') }}</span>
                </x-button>
            </span>
        </x-slot:actions>


    <div class="mm-modes" data-matrix-modes>
        <x-ui.relation-tabs
            wire-target="tab"
            :active="$this->resolvedTab"
            :tabs="[
                ['key' => 'matrix', 'label' => __('reports.matrix.tab_matrix')],
                ['key' => 'activities', 'label' => __('reports.matrix.tab_activities')],
            ]"
        />
    </div>

    @unless ($onActivities)
        @php
            $counts = $matrix['counts'];
            $focusButtons = [
                'missing' => ['label' => __('reports.matrix.focus_missing'), 'tone' => 'text-status-critical'],
                // hc-hr keeps red for what is due; the other two counts are ink.
                'waiting' => ['label' => __('reports.matrix.focus_waiting'), 'tone' => 'text-ink'],
                'current' => ['label' => __('reports.matrix.focus_current'), 'tone' => 'text-ink'],
            ];
        @endphp
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-3" data-matrix-focus role="group" aria-label="{{ __('reports.matrix.focus_label') }}">
            @foreach ($focusButtons as $key => $button)
                <button type="button" wire:click="setFocus('{{ $key }}')" aria-pressed="{{ $this->resolvedFocus === $key ? 'true' : 'false' }}" data-test="matrix-focus-{{ $key }}"
                    class="flex min-h-14 touch-manipulation items-center justify-between gap-3 rounded-surface border shadow-e1 {{ $this->resolvedFocus === $key ? '' : 'bg-card' }} px-4 py-2 text-start transition focus-visible:outline-2 focus-visible:outline-offset-2 {{ $this->resolvedFocus === $key ? 'border-primary bg-primary/5 dark:border-brand dark:bg-surface-2' : 'border-secondary-soft bg-white dark:border-line dark:bg-surface-1' }}">
                    <span class="text-sm font-medium">{{ $button['label'] }}</span>
                    <span class="text-2xl font-bold tabular-nums {{ $button['tone'] }}">{{ $counts[$key] }}</span>
                </button>
            @endforeach
        </div>
    @endunless

<div class="relative" wire:loading.delay.attr="aria-busy" wire:target="proposal,donor,center,city,program,indicator,pillar,from,to,year,mine,view,group,search,tab,pwd,focus,thisYear,wholeGrant,toggleMine,setFocus,groupBy,clearFilters,gotoPage,nextPage,previousPage" data-loading-region>
    @if ($onActivities)
        @include('tracking::pages.reports._monthly-matrix-activities')
    @elseif ($this->matrix['rows'] === [])
        @include('tracking::pages.reports._monthly-matrix-toolbar')
        @include('tracking::pages.reports._monthly-matrix-empty', ['emptyIcon' => 'table-cells', 'emptyHeading' => __('reports.matrix.no_matching_indicators')])
    @else
        @include('tracking::pages.reports._monthly-matrix-summary')
        @include('tracking::pages.reports._monthly-matrix-beneficiaries')
        @include('tracking::pages.reports._monthly-matrix-toolbar')
        @include('tracking::pages.reports._monthly-matrix-cards')
        <p class="mm-pooled-note" data-matrix-pooled-note>{{ __('reports.matrix.pooled_note') }}</p>
    @endif
    {{-- Loading recipe (x-ui.skeleton): after the delay a skeleton covers the stale table. --}}
    <div class="hidden" wire:loading.delay.class.remove="hidden" wire:target="proposal,donor,center,city,program,indicator,pillar,from,to,year,mine,view,group,search,tab,pwd,focus,thisYear,wholeGrant,toggleMine,setFocus,groupBy,clearFilters,gotoPage,nextPage,previousPage">
        <x-ui.skeleton variant="row" :count="4" class="absolute inset-0 z-10 overflow-hidden rounded-xl bg-ground/90 p-4 dark:bg-surface-1/90" />
    </div>
</div>
</x-desk.register>
