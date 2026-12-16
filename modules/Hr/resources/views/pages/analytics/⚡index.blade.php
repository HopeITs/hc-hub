<?php

use App\Support\Metrics\OrgMetrics;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Support\Desk\Cards\HeadcountCard;
use Modules\Hr\Support\Desk\HrStatistics;
use Modules\Hr\Support\Desk\HrViewer;
use Modules\Hr\Support\Reports\ReportCatalog;
use Modules\Hr\Support\Reports\StaffAnalyticsAccess;

new #[Layout('layouts::desk'), Title('hr_nav.analytics')] class extends Component {
    public function mount(): void
    {
        abort_unless(StaffAnalyticsAccess::allows(Auth::user()), 403);
    }

    /** @return array<string, array{route: string, title: string, lead?: string}> */
    #[Computed]
    public function cards(): array
    {
        $user = Auth::user();
        $cards = [];

        foreach (ReportCatalog::visibleTo($user) as $key => $report) {
            $cards[$key] = [
                'route' => $report['route'],
                'title' => ReportCatalog::title($key),
                'lead' => ReportCatalog::lead($key),
            ];
        }

        if (StaffAnalyticsAccess::canViewStatistics($user)) {
            $cards['contracts'] = ['route' => 'hr.statistics.contracts', 'title' => __('hr_statistics.titles.contracts')];

            if (StaffAnalyticsAccess::canViewSalaries($user)) {
                $cards['salaries'] = ['route' => 'hr.statistics.salaries', 'title' => __('hr_statistics.titles.salaries')];
            }

            $cards['general'] = ['route' => 'hr.statistics.general', 'title' => __('hr_statistics.titles.general')];
        }

        return $cards;
    }

    /** @return array{totals: array{active: int, contracts: int, ending: int, employees: int}, inProjects: array{label: string, value: int}|null}|null */
    #[Computed]
    public function overview(): ?array
    {
        $user = Auth::user();
        if (! StaffAnalyticsAccess::canViewStatistics($user)) {
            return null;
        }

        $cities = HrViewer::for($user)->cityScope();
        $metrics = app(OrgMetrics::class);

        return [
            'totals' => app(HrStatistics::class)->totals($cities),
            'inProjects' => $metrics->has(HeadcountCard::InProjects) ? [
                'label' => $metrics->label(HeadcountCard::InProjects),
                'value' => $metrics->value(HeadcountCard::InProjects, $cities),
            ] : null,
        ];
    }
}; ?>

<x-desk.register heading-id="hr-analytics-heading" :title="__('hr_nav.analytics')">
    <div class="grid gap-6">
        @if ($overview = $this->overview)
            @php
                $totals = $overview['totals'];
                $inProjects = $overview['inProjects'];
            @endphp

            <div @class(['grid grid-cols-2 gap-4', 'md:grid-cols-4' => $inProjects === null, 'md:grid-cols-3 xl:grid-cols-5' => $inProjects !== null]) data-testid="staff-analytics-overview">
                <x-ui.stat-tile :label="__('hr_statistics.totals.active')" :value="number_format($totals['active'])" icon="user-group" tone="good" />
                <x-ui.stat-tile :label="__('hr_statistics.totals.contracts')" :value="number_format($totals['contracts'])" icon="document-text" />
                <x-ui.stat-tile :label="__('hr_statistics.totals.ending')" :value="number_format($totals['ending'])" icon="clock" tone="warn" />
                <x-ui.stat-tile :label="__('hr_statistics.totals.employees')" :value="number_format($totals['employees'])" icon="users" />
                @if ($inProjects !== null)
                    <x-ui.stat-tile :label="$inProjects['label']" :value="number_format($inProjects['value'])" :denominator="number_format($totals['active'])" icon="briefcase" data-metric="employees_in_projects" />
                @endif
            </div>
        @endif

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->cards as $key => $card)
                <a href="{{ route($card['route']) }}" wire:navigate wire:key="report-card-{{ $key }}" data-testid="report-card-{{ $key }}" class="block rounded-panel border border-panel-border bg-white p-5 shadow-card transition-[translate,box-shadow] hover:-translate-y-0.5 hover:shadow-card-hover motion-reduce:transition-none motion-reduce:hover:translate-y-0 dark:border-transparent dark:bg-surface-1 dark:shadow-raised">
                    <h2 class="text-base font-bold text-secondary-dark dark:text-ink">{{ $card['title'] }}</h2>
                    @isset($card['lead'])
                        <p class="mt-2 type-meta text-secondary-medium dark:text-ink-muted">{{ $card['lead'] }}</p>
                    @endisset
                </a>
            @endforeach
        </div>
    </div>
</x-desk.register>
