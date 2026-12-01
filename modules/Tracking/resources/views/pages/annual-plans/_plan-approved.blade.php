{{-- Step 6: the approved plan, live. The calendar, MEAL's follow-up tasks, and what happens next. --}}
<x-ui.panel data-plan-step="approved">
    <div class="flex flex-col gap-4 p-5">
        <div>
            <h2 class="text-lg font-bold">✓ {{ __('annual_plans.wf.approved_title') }}</h2>
            <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.approved_question', ['name' => $plan->approver?->name ?? '—', 'date' => $plan->approved_at ? $formatMoment($plan->approved_at) : '—']) }}</p>
        </div>
        @include('tracking::pages.annual-plans._plan-gantt')

        @if ($plan->followUps->isNotEmpty())
            <div class="flex flex-col gap-2">
                <h3 class="type-label text-desk-ink-3">{{ __('annual_plans.wf.follow_ups_title') }}</h3>
                @foreach ($plan->followUps as $followUp)
                    @php $followItem = $plan->items->firstWhere('id', $followUp->activity_plan_item_id); @endphp
                    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-desk-line bg-tint p-2.5" wire:key="afu-{{ $followUp->id }}">
                        <b class="min-w-0" dir="auto">{{ $followItem?->activity?->statement }}</b>
                        <span class="text-sm text-desk-ink-2">{{ $followUp->trigger->label() }}</span>
                        <span class="text-sm" dir="auto">→ {{ $followUp->description }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <ol class="flex flex-col gap-2 text-sm">
            @foreach ([__('annual_plans.wf.next_1'), __('annual_plans.wf.next_2'), __('annual_plans.wf.next_3')] as $nextIndex => $nextLine)
                <li class="flex items-start gap-2.5">
                    <span class="grid size-6 shrink-0 place-items-center rounded-full bg-brand-soft text-xs font-bold text-brand-ink" aria-hidden="true">{{ $nextIndex + 1 }}</span>
                    <span>{!! $nextLine !!}</span>
                </li>
            @endforeach
        </ol>
    </div>
</x-ui.panel>

@include('tracking::pages.annual-plans._plan-live')

@if (app(\Modules\Tracking\Actions\AnnualPlans\ManagePlanMilestones::class)->mayView(auth()->user(), $plan))
    @include('tracking::pages.annual-plans._plan-milestones')
@endif

@include('tracking::pages.annual-plans._plan-updates')
