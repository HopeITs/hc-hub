@php $chart = $this->locationRiskChart; $landscape = $this->riskLandscape; @endphp
@if (count($chart['categories']) > 0)
    <x-ui.panel :title="__('risks.risks_by_project')" :subtitle="__('risks.risks_by_project_hint')">
        <div class="px-2 pt-3 pb-2">
            <div class="flex flex-wrap items-center gap-4 px-2 pb-2" role="group" aria-label="{{ __('risks.risks_by_project') }}">
                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-secondary-dark dark:text-ink">
                    <span class="size-2.5 shrink-0 rounded-full bg-primary dark:bg-status-critical" aria-hidden="true"></span>
                    {{ __('risks.challenges') }} · <span class="tabular-nums">{{ $landscape['challenges'] }}</span>
                </span>
                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-secondary-medium dark:text-ink-muted">
                    <span class="size-2.5 shrink-0 rounded-full bg-secondary-light dark:bg-ink-faint" aria-hidden="true"></span>
                    {{ __('risks.potential_risks') }} · <span class="tabular-nums">{{ $landscape['potential'] }}</span>
                </span>
            </div>

            <x-ui.chart
                type="bar"
                horizontal
                :label="__('risks.risks_by_project')"
                :series="$chart['series']"
                :categories="$chart['categories']"
                :tones="['critical', 'neutral']"
                :height="max(count($chart['categories']) * 44, 160)"
            />
        </div>
    </x-ui.panel>
@endif
