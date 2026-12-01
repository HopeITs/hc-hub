{{--
    Plan preparation as one sectioned page (2026-11-17, replaces the 4-step
    wizard): the proposal, the activities, their dates and places, and the
    check-and-send summary are all on screen at once. A sticky index follows
    the scroll and marks each section done or waiting; one sticky footer holds
    the send button. Included by ⚡plan.blade.php in plan mode.
--}}
@php
    $items = $plan->items;
    $savedPicks = $items->pluck('result_id')->map(fn (int $id): string => (string) $id)->sort()->values()->all();
    $currentPicks = collect($picked)->sort()->values()->all();
    $picksUnsaved = $savedPicks !== $currentPicks;
    $readyCount = $items->where('is_ready', true)->count();
    $allReady = $items->isNotEmpty() && $readyCount === $items->count();
    $sections = [
        ['id' => 'proposal', 'label' => __('annual_plans.wf.proposal_title'), 'state' => 'done'],
        ['id' => 'activities', 'label' => __('annual_plans.wf.activities_title'), 'state' => $items->isNotEmpty() && ! $picksUnsaved ? 'done' : 'todo'],
        ['id' => 'dates', 'label' => __('annual_plans.wf.dates_title'), 'state' => $allReady ? 'done' : ($items->isEmpty() ? 'todo' : 'attention')],
        ['id' => 'send', 'label' => __('annual_plans.wf.send_title'), 'state' => 'todo'],
    ];
@endphp

<div class="flex min-w-0 flex-col gap-4.5" x-data="{
        current: 'proposal',
        init() {
            const observer = new IntersectionObserver((entries) => {
                entries.filter((entry) => entry.isIntersecting).forEach((entry) => { this.current = entry.target.dataset.planSection; });
            }, { rootMargin: '-30% 0px -60% 0px' });
            this.$root.querySelectorAll('[data-plan-section]').forEach((section) => observer.observe(section));
        },
        go(id) {
            const target = this.$root.querySelector(`[data-plan-section='${id}']`);
            target?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
            this.current = id;
        },
    }">
    <nav class="sticky top-0 z-5 flex flex-wrap gap-1.5 rounded-panel border border-panel-border bg-paper p-1.5 shadow-card" aria-label="{{ __('common.sections_in_this_form') }}" data-plan-index>
        @foreach ($sections as $index => $section)
            <a href="#plan-{{ $section['id'] }}" x-on:click.prevent="go('{{ $section['id'] }}')"
                class="flex min-h-9.5 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-desk-ink-2 hover:bg-tint" :class="{ 'bg-brand-soft text-brand-ink': current === '{{ $section['id'] }}' }"
                :aria-current="current === '{{ $section['id'] }}' ? 'true' : null" data-plan-index-item="{{ $section['id'] }}" data-section-state="{{ $section['state'] }}">
                <span @class(['grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold', 'bg-status-good-soft text-status-good' => $section['state'] === 'done', 'bg-status-warn-soft text-status-warn' => $section['state'] === 'attention', 'bg-sunk text-desk-ink-2' => $section['state'] === 'todo']) aria-hidden="true">{{ $section['state'] === 'done' ? '✓' : ($section['state'] === 'attention' ? '!' : $index + 1) }}</span>
                <span>{{ $section['label'] }}</span>
            </a>
        @endforeach
    </nav>

    <div id="plan-proposal" class="scroll-mt-18" data-plan-section="proposal">@include('tracking::pages.annual-plans._plan-step-proposal')</div>
    <div id="plan-activities" class="scroll-mt-18" data-plan-section="activities">@include('tracking::pages.annual-plans._plan-step-activities', ['picksUnsaved' => $picksUnsaved])</div>
    <div id="plan-dates" class="scroll-mt-18" data-plan-section="dates">
        @if ($items->isEmpty())
            <x-ui.panel data-plan-step="dates">
                <div class="p-5">
                    <h2 class="text-lg font-bold">{{ __('annual_plans.wf.dates_title') }}</h2>
                    <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.dates_need_activities') }}</p>
                </div>
            </x-ui.panel>
        @else
            @include('tracking::pages.annual-plans._plan-step-dates')
        @endif
    </div>
    <div id="plan-send" class="scroll-mt-18" data-plan-section="send">
        @if ($items->isNotEmpty())
            @include('tracking::pages.annual-plans._plan-step-send')
        @endif
    </div>

    <div class="sticky bottom-0 z-5 flex flex-wrap items-center gap-2.5 rounded-panel border border-panel-border bg-paper p-3 shadow-card" data-plan-footer>
        <span class="min-w-0 flex-1 text-sm" data-plan-footer-state>
            @if ($picksUnsaved && $picked !== [])
                {{ __('annual_plans.wf.footer_save_activities') }}
            @elseif ($items->isEmpty())
                {{ __('annual_plans.wf.footer_pick_activities') }}
            @elseif (! $allReady)
                {{ __('annual_plans.wf.ready_count', ['ready' => $readyCount, 'total' => $items->count()]) }}
            @else
                {{ __('annual_plans.wf.footer_ready') }}
            @endif
        </span>
        @if (! $allReady || $picksUnsaved)
            <x-ui.button tone="neutral" size="sm" type="button" x-on:click="go('{{ $items->isEmpty() || $picksUnsaved ? 'activities' : 'dates' }}')" data-test="plan-show-missing">{{ __('annual_plans.wf.footer_show_me') }}</x-ui.button>
        @endif
        <x-ui.button tone="primary" size="sm" type="button" wire:click="submitPlan" wire:loading.attr="disabled" wire:target="submitPlan" :disabled="! $allReady || $picksUnsaved" data-test="send-to-meal">{{ __('annual_plans.wf.send_button') }} ✓</x-ui.button>
    </div>
</div>
