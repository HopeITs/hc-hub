{{--
    The monthly updates of an approved plan: for every centre, each month that
    has started, with where its update stands and a way in. The project manager
    of a centre fills theirs here; everyone involved opens them to read.
--}}
@php
    $execution = $this->execution;
    $today = \Carbon\CarbonImmutable::today();
    $months = array_reverse($execution->startedMonths($today));
@endphp

<x-ui.panel data-plan-updates>
    <div class="flex flex-col gap-4 p-5">
        <div>
            <h2 class="text-lg font-bold">{{ __('annual_plans.up.updates_title') }}</h2>
            <p class="text-sm text-desk-ink-2">{{ __('annual_plans.up.updates_intro') }}</p>
        </div>
        @if ($months === [])
            <x-ui.alert tone="info" data-plan-not-started>{{ __('annual_plans.up.plan_not_started', ['date' => $execution->calendar->begin->translatedFormat(__('formats.date'))]) }}</x-ui.alert>
        @endif
        @foreach ($execution->locations() as $centre)
            @if ($months !== [])
                <div class="flex flex-col gap-2" wire:key="centre-{{ $centre->id }}" data-centre-updates="{{ $centre->id }}">
                    <h3 class="type-label text-desk-ink-3">{{ $centre->label() }}</h3>
                    @foreach ($months as $month)
                        @php
                            $update = $execution->update($centre, $month);
                            $ended = $today->gte($month->addMonth());
                            $late = ($update === null || $update->status === \Modules\Tracking\Enums\PlanUpdateStatus::Draft) && $today->gt(\Modules\Tracking\Support\PlanCalendar::dueDateOf($month));
                        @endphp
                        <a class="flex flex-wrap items-center gap-3 rounded-lg border border-desk-line bg-paper p-3 hover:bg-tint" href="{{ route('plan-updates.show', [$plan, $centre, $month->format('Y-m')]) }}" wire:navigate data-update-link="{{ $centre->id }}-{{ $month->format('Y-m') }}">
                            <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-sunk text-xs font-bold" aria-hidden="true">{{ $month->translatedFormat('M') }}</span>
                            <span class="min-w-0 flex-1"><b>{{ $month->translatedFormat('F Y') }}</b>
                                <span class="block text-sm text-desk-ink-2">
                                    @if ($update?->sent_at) {{ __('annual_plans.up.sent_on', ['date' => $update->sent_at->translatedFormat('j M')]) }}
                                    @elseif ($ended) {{ __('annual_plans.up.due_on', ['date' => \Modules\Tracking\Support\PlanCalendar::dueDateOf($month)->translatedFormat('j M')]) }}
                                    @else {{ __('annual_plans.up.month_in_progress') }}
                                    @endif
                                </span>
                            </span>
                            @if ($execution->calendar->isQuarterEnd($month))<x-ui.chip tone="active">{{ __('annual_plans.up.quarterly') }}</x-ui.chip>@endif
                            @include('tracking::pages.annual-plans._update-status-pill', ['update' => $update, 'late' => $late])
                        </a>
                    @endforeach
                </div>
            @endif
        @endforeach
    </div>
</x-ui.panel>
