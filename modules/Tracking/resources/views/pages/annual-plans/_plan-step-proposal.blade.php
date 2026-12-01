{{-- Section 1 of the plan: the proposal it is for. Dates and governorates come from it. --}}
@php
    $proposal = $plan->proposal;
@endphp

<x-ui.panel data-plan-step="proposal">
    <div class="flex flex-col gap-4 p-5">
        <div>
            <h2 class="text-lg font-bold">{{ __('annual_plans.wf.proposal_title') }}</h2>
            <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.proposal_question') }}</p>
        </div>
        <div class="flex items-start gap-3.5 rounded-lg border-2 border-primary bg-brand-soft px-4 py-3.5">
            <input type="radio" class="mt-1 accent-primary" checked disabled aria-label="{{ $proposal->name }}">
            <div>
                <b dir="auto">{{ $proposal->name }}</b>
                <span class="text-sm text-desk-ink-2">{{ $proposal->internal_project_number }} · {{ $plan->program?->name }}</span><br>
                <span class="text-sm tabular-nums">{{ $formatMoment($this->calendar->begin) }} → {{ $formatMoment($this->calendar->end) }} · {{ trans_choice('annual_plans.wf.weeks_count', $this->calendar->weekCount(), ['count' => $this->calendar->weekCount()]) }} · {{ implode(__('common.list_separator'), $this->cityNames) ?: __('annual_plans.wf.no_centres') }}</span>
            </div>
        </div>
        <x-ui.alert tone="info">{!! __('annual_plans.wf.own_program_only') !!}</x-ui.alert>
    </div>
</x-ui.panel>
