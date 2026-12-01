{{-- Section 3 of the plan: per activity, how it runs, what it counts, its batches and places. --}}
@php
    $items = $plan->items;
    $readyCount = $items->where('is_ready', true)->count();
@endphp

<x-ui.panel data-plan-step="dates">
    <div class="flex flex-col gap-4 p-5">
        <div>
            <h2 class="text-lg font-bold">{{ __('annual_plans.wf.dates_title') }}</h2>
            <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.dates_question') }}</p>
        </div>

        @if ($plan->sent_back_reason)
            <x-ui.alert tone="danger" data-sent-back><b>{{ __('annual_plans.wf.sent_back_by', ['name' => $plan->sentBackBy?->name ?? __('annual_plans.wf.meal')]) }}</b> “<span class="whitespace-pre-line" dir="auto">{{ $plan->sent_back_reason }}</span>” {{ __('annual_plans.wf.fix_and_send') }}</x-ui.alert>
        @endif

        {{-- The whole-plan calendar scrolls with the page: pinned (sticky) it stayed
             over the activity being filled (AP-1 UAT). --}}
        <div class="flex flex-col gap-2 rounded-lg border border-desk-line bg-paper p-3" data-dates-calendar>
            <div class="flex flex-wrap items-center gap-2.5">
                <h3 class="type-label min-w-0 flex-1 text-desk-ink-3">{{ __('annual_plans.wf.whole_plan') }}</h3>
                <x-ui.button tone="ghost" size="sm" type="button" wire:click="$toggle('showPlanCalendar')" aria-expanded="{{ $showPlanCalendar ? 'true' : 'false' }}" data-test="toggle-plan-calendar">{{ $showPlanCalendar ? __('annual_plans.wf.hide_calendar') : __('annual_plans.wf.show_calendar') }}</x-ui.button>
            </div>
            @if ($showPlanCalendar)
                @include('tracking::pages.annual-plans._plan-gantt')
            @endif
        </div>

        <p><b data-ready-count>{{ __('annual_plans.wf.ready_count', ['ready' => $readyCount, 'total' => $items->count()]) }}</b></p>

        <div class="flex flex-col gap-2.5">
            @foreach ($items as $item)
                @php $isOpen = $openItemId === $item->id; @endphp
                <div class="overflow-hidden rounded-lg border border-desk-line bg-paper" wire:key="item-{{ $item->id }}" data-plan-item="{{ $item->id }}">
                    @include('tracking::pages.annual-plans._plan-item-head', ['item' => $item, 'isOpen' => $isOpen, 'readOnly' => false])
                    @if ($isOpen)
                        @include('tracking::pages.annual-plans._plan-item-form', ['item' => $item])
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</x-ui.panel>
