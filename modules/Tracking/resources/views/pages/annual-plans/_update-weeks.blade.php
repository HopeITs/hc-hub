{{-- Part 1, step 1: what happened to each batch in each week of the month. --}}
@use('Modules\Tracking\Enums\PlanWeekStatus')

@php
    $rows = $this->rows;
    $mondays = $this->mondays;
    /* Native selects on purpose: a week cell is 160px wide and there are dozens of them; the shared form select is a full-height dropdown with a stacked label. */
    $select = 'h-9.5 w-full rounded-lg border bg-paper px-2 text-sm text-desk-ink disabled:bg-sunk disabled:text-desk-ink-2';
    $selectOk = 'border-desk-line-2';
    $selectBad = 'border-2 border-primary';
@endphp

<div class="flex flex-col gap-2.5" data-update-weeks>
    <h3 class="text-lg font-bold">1. {{ __('annual_plans.up.weeks_title') }}</h3>
    @unless ($readOnly)
        <div class="flex flex-wrap items-center gap-2.5">
            <p class="min-w-0 flex-1 text-sm text-desk-ink-2">{!! __('annual_plans.up.weeks_help') !!}</p>
            <x-ui.button tone="neutral" size="sm" type="button" wire:click="fillFromPlan" wire:loading.attr="disabled" wire:target="fillFromPlan" data-test="fill-from-plan">{{ __('annual_plans.up.fill_from_plan') }}</x-ui.button>
        </div>
    @endunless
    @forelse ($rows as $row)
        @php $item = $row['item']; $batch = $row['batch']; @endphp
        <div class="flex flex-col gap-2.5 rounded-lg border border-desk-line p-3.5" wire:key="wk-{{ $batch->id }}">
            <div class="flex flex-wrap items-center gap-2.5">
                <b dir="auto">{{ $item->activity?->statement }}</b>
                <x-ui.tag>{{ $item->is_single_week ? __('annual_plans.wf.week_n', ['n' => $row['index'] + 1]) : __('annual_plans.wf.batch_n', ['n' => $row['index'] + 1]) }}</x-ui.tag>
                <span class="text-xs text-desk-ink-3">{{ __('annual_plans.up.planned_range', ['range' => $batch->start_week->translatedFormat('j M').($item->is_single_week ? '' : ' – '.$batch->end_week->translatedFormat('j M'))]) }}</span>
            </div>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                @foreach ($mondays as $monday)
                    @php
                        $key = $batch->id.'|'.$monday->toDateString();
                        $entry = $draft['weeks'][$key] ?? ['status' => '', 'reason' => '', 'new_week' => ''];
                        $value = PlanWeekStatus::tryFrom((string) $entry['status']);
                        $planned = $monday->betweenIncluded($batch->start_week, $batch->end_week);
                    @endphp
                    <div @class(['flex flex-col gap-1.5 rounded-lg border border-desk-line p-2', 'bg-tint' => $planned, 'bg-paper' => ! $planned]) wire:key="wkc-{{ $key }}" data-week-cell="{{ $planned ? 'planned' : 'free' }}">
                        <small class="text-xs text-desk-ink-3">{{ __('annual_plans.wf.week_of', ['date' => $monday->translatedFormat('j M')]) }}@if ($planned) · {{ __('annual_plans.up.planned') }}@endif</small>
                        <select class="{{ $select }} {{ $this->isMissing('week:'.$key) ? $selectBad : $selectOk }}" wire:model.live="draft.weeks.{{ $key }}.status" @disabled($readOnly) aria-label="{{ $item->activity?->statement }} · {{ $monday->translatedFormat('j M') }}">
                            <option value="">{{ $planned ? __('annual_plans.up.choose') : __('annual_plans.up.nothing') }}</option>
                            @foreach (PlanWeekStatus::cases() as $case)
                                <option value="{{ $case->value }}">{{ $case->label() }}</option>
                            @endforeach
                        </select>
                        @if ($value === PlanWeekStatus::Rescheduled)
                            <select class="{{ $select }} {{ $this->isMissing('new_week:'.$key) ? $selectBad : $selectOk }}" wire:model="draft.weeks.{{ $key }}.new_week" @disabled($readOnly) aria-label="{{ __('annual_plans.up.new_week') }}">
                                <option value="">{{ __('annual_plans.up.new_week') }}…</option>
                                @foreach ($this->laterWeeks($monday->toDateString()) as $optionValue => $optionLabel)
                                    <option value="{{ $optionValue }}">{{ $optionLabel }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if ($value?->needsReason() || filled($entry['reason'] ?? null))
                            <x-ui.form-input
                                wire:model.live.blur="draft.weeks.{{ $key }}.reason"
                                :label="$value?->needsReason() ? __('annual_plans.up.why_required') : __('annual_plans.wf.note')"
                                :placeholder="$value?->needsReason() ? __('annual_plans.up.why_required') : __('annual_plans.wf.note')"
                                :disabled="$readOnly"
                                :class="$this->isMissing('reason:'.$key) ? 'rounded-lg ring-2 ring-primary' : ''"
                                compact
                                hide-label
                                dir="auto"
                            />
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @empty
        <p class="text-sm text-desk-ink-3" data-no-batches>{{ __('annual_plans.up.no_batches') }}</p>
    @endforelse
</div>
