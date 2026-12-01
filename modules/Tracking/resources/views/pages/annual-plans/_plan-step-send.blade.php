{{-- Section 4 of the plan: the summary and the calendar. The send button sits in the page footer. --}}
@php
    $governorates = array_values(array_intersect_key($this->cityNames, array_flip(array_unique(array_merge(...array_map(fn ($item) => $item->cityIds(), $plan->items->all()))))));
    $facts = [
        ['label' => __('annual_plans.wf.fact_proposal'), 'value' => $plan->proposal->name, 'numeric' => false],
        ['label' => __('annual_plans.wf.fact_activities'), 'value' => $plan->items->count(), 'numeric' => true],
        ['label' => __('annual_plans.wf.fact_governorates'), 'value' => implode(__('common.list_separator'), $governorates), 'numeric' => false],
        ['label' => __('annual_plans.wf.fact_weeks'), 'value' => $this->calendar->weekCount(), 'numeric' => true],
    ];
@endphp

<x-ui.panel data-plan-step="send">
    <div class="flex flex-col gap-4 p-5">
        <div>
            <h2 class="text-lg font-bold">{{ __('annual_plans.wf.send_title') }}</h2>
            <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.send_question') }}</p>
        </div>
        <dl class="grid grid-cols-2 gap-2.5 md:grid-cols-4">
            @foreach ($facts as $fact)
                <div class="flex min-w-0 flex-col gap-1 rounded-lg bg-sunk p-3">
                    <dt class="type-label text-desk-ink-3">{{ $fact['label'] }}</dt>
                    <dd @class(['font-bold', 'tabular-nums' => $fact['numeric']]) dir="auto">{{ $fact['value'] }}</dd>
                </div>
            @endforeach
        </dl>
        @include('tracking::pages.annual-plans._plan-gantt')
        <x-ui.alert tone="info">{{ __('annual_plans.wf.send_info') }}</x-ui.alert>
        @error('plan') <p class="text-xs font-bold text-status-critical">{{ $message }}</p> @enderror
    </div>
</x-ui.panel>
