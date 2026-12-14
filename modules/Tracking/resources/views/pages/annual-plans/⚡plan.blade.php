<?php

use Modules\Tracking\Livewire\Concerns\AnnualPlans\AssignsPlanOfficers;
use Modules\Tracking\Livewire\Concerns\AnnualPlans\EditsActivityPlan;
use Modules\Tracking\Models\ActivityPlan;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * One annual activity plan (2026-11-11 workflow): the program manager's
 * four steps, the MEAL manager's review, and the approved plan. A record page
 * of its own (records are pages, 2026-11-04).
 */
new #[Layout('layouts::desk'), Title('titles.annual_plan')] class extends Component {
    use AssignsPlanOfficers;
    use EditsActivityPlan;

    public function mount(ActivityPlan $activityPlan): void
    {
        Gate::authorize('view', $activityPlan);

        $this->planId = $activityPlan->id;
    }
};
?>

@use('Modules\Tracking\Enums\ActivityPlanStatus')

@php
    $plan = $this->plan;
    $mode = $this->mode;
    $railIndex = match ($plan->status) {
        ActivityPlanStatus::Approved => 5,
        ActivityPlanStatus::InReview => 4,
        ActivityPlanStatus::Draft => $plan->step,
    };
    $steps = [
        __('annual_plans.wf.step_proposal'),
        __('annual_plans.wf.step_activities'),
        __('annual_plans.wf.step_dates'),
        __('annual_plans.wf.step_send'),
        __('annual_plans.wf.step_review'),
        __('annual_plans.wf.step_approved'),
    ];
    $formatMoment = fn (\Carbon\CarbonInterface $moment): string => $moment->translatedFormat(__('formats.date'));
@endphp

<section class="@container/detail flex w-full flex-1 flex-col gap-6" data-activity-plan="{{ $plan->id }}" data-plan-mode="{{ $mode }}">
    <x-ui.detail-header
        :back="\App\Support\BackUrl::for(route('annual-plans.index'))"
        :breadcrumbs="[
            ['label' => __('common.annual_plans'), 'url' => route('annual-plans.index')],
            ['label' => $plan->proposal->name],
            ['label' => $plan->program?->name ?? '—'],
        ]"
        :title="$plan->proposal->name"
        :subtitle="$plan->program?->name"
    >
        <x-slot:meta>
            @php
                $isSentBack = $plan->sent_back_reason && $plan->status === ActivityPlanStatus::Draft;
                $statusTone = match ($plan->status) {
                    ActivityPlanStatus::Approved => 'good',
                    ActivityPlanStatus::InReview => 'active',
                    ActivityPlanStatus::Draft => $isSentBack ? 'critical' : 'neutral',
                };
            @endphp
            <x-status :tone="$statusTone" data-plan-status="{{ $plan->status->value }}">{{ $isSentBack ? __('annual_plans.wf.status_sent_back') : $plan->status->label() }}</x-status>
            <span class="tabular-nums">{{ $formatMoment($this->calendar->begin) }} → {{ $formatMoment($this->calendar->end) }} · {{ trans_choice('annual_plans.wf.weeks_count', $this->calendar->weekCount(), ['count' => $this->calendar->weekCount()]) }}</span>
            @if ($plan->submitted_at !== null && $plan->submitter !== null)
                <span class="tabular-nums">{{ __('annual_plans.wf.sent_by_on', ['name' => $plan->submitter->name, 'date' => $formatMoment($plan->submitted_at)]) }}</span>
            @endif
            @if ($plan->approved_at !== null && $plan->approver !== null)
                <span class="tabular-nums">{{ __('annual_plans.wf.approved_by_on', ['name' => $plan->approver->name, 'date' => $formatMoment($plan->approved_at)]) }}</span>
            @endif
        </x-slot:meta>
    </x-ui.detail-header>

    <div class="flex min-w-0 flex-col gap-4.5">
        @php
            $viewer = auth()->user();
            $guideKey = match (true) {
                $mode === 'plan' || $mode === 'wait' => 'pm',
                $mode === 'review' || \Modules\Tracking\Policies\ActivityPlanPolicy::isMealManager($viewer) => 'meal',
                $viewer->hasRole('General Manager') && ! $viewer->hasRole('Super Admin') => 'ceo',
                $viewer->hasRole('MEAL') => 'officer',
                $viewer->employee_id !== null && collect($this->execution->locations())->contains(fn ($centre) => (int) $centre->responsible_employee_id === (int) $viewer->employee_id) => 'centre',
                default => 'viewer',
            };
        @endphp
        <div class="flex flex-wrap items-center gap-2.5">
            <div class="min-w-0 flex-1">@include('tracking::pages.annual-plans._guide', ['guideKey' => $guideKey])</div>
            <x-button :wire:navigate="false" variant="quiet" size="sm" :href="route('activity-plans.export', [$plan, 'format' => 'pdf'])" target="_blank" rel="noopener" data-test="plan-export-pdf">{{ __('annual_plans.up.export_pdf') }}</x-button>
            <x-button :wire:navigate="false" variant="quiet" size="sm" :href="route('activity-plans.export', [$plan, 'format' => 'xlsx'])" data-test="plan-export-excel">{{ __('annual_plans.up.export_excel') }}</x-button>
        </div>
        <ol class="grid grid-cols-3 gap-2 md:grid-cols-6" aria-label="{{ __('annual_plans.wf.progress') }}" data-plan-rail>
            @foreach ($steps as $index => $label)
                @include('tracking::pages.annual-plans._step', ['number' => $index + 1, 'label' => $label, 'done' => $index < $railIndex, 'now' => $index === $railIndex])
            @endforeach
        </ol>

        @if ($mode === 'plan')
            @include('tracking::pages.annual-plans._plan-sections')
        @elseif ($mode === 'review')
            @include('tracking::pages.annual-plans._plan-review')
        @elseif ($plan->status === ActivityPlanStatus::Approved)
            @include('tracking::pages.annual-plans._plan-approved')
        @elseif ($plan->status === ActivityPlanStatus::InReview)
            <x-card flush data-plan-waiting>
                <div class="flex flex-col gap-4 p-5">
                    <div>
                        <h2 class="text-lg font-bold">{{ $mode === 'wait' ? __('annual_plans.wf.with_meal_title') : __('annual_plans.wf.in_review_title') }}</h2>
                        <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.with_meal_body', ['date' => $formatMoment($plan->submitted_at)]) }}</p>
                    </div>
                    @include('tracking::pages.annual-plans._plan-gantt')
                </div>
            </x-card>
        @else
            <x-card flush data-plan-preparing>
                <div class="flex flex-col gap-4 p-5">
                    <div>
                        <h2 class="text-lg font-bold">{{ __('annual_plans.wf.preparing_title') }}</h2>
                        <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.preparing_body', ['step' => $plan->step + 1]) }}</p>
                    </div>
                    @if ($plan->sent_back_reason)
                        <x-ui.alert tone="danger"><b>{{ __('annual_plans.wf.sent_back_banner') }}</b> “<span class="whitespace-pre-line" dir="auto">{{ $plan->sent_back_reason }}</span>”</x-ui.alert>
                    @endif
                    @if ($plan->items->isNotEmpty())
                        @include('tracking::pages.annual-plans._plan-gantt')
                    @endif
                </div>
            </x-card>
        @endif
    </div>
</section>
