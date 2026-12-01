{{--
    The project manager's monthly update: Part 1, activity tracking (1. weeks,
    2. numbers and supporting files); Part 2, monthly report (3. narrative and
    beneficiaries, 4. check and send). The check step shows everything read
    only. Sending opens after the month ends and once last month is approved.
--}}
@php
    $steps = [__('annual_plans.up.step_weeks'), __('annual_plans.up.step_numbers'), __('annual_plans.up.step_narrative'), __('annual_plans.up.step_send')];
    $readOnly = $step === 3;
    $blockers = $this->blockers;
@endphp

@if ($record?->status === \Modules\Tracking\Enums\PlanUpdateStatus::Returned)
    <x-ui.alert tone="danger" data-returned-banner><b>{{ __('annual_plans.up.returned_by', ['name' => $record->returner?->name ?? '—']) }}</b> “<span dir="auto">{{ $record->return_reason }}</span>” {{ __('annual_plans.up.returned_keeps') }}</x-ui.alert>
@endif
@if ($record !== null && $record->questions->isNotEmpty())
    <x-ui.alert tone="warning" data-questions-banner><b>{{ __('annual_plans.up.questions_on_update') }}</b>
        @foreach ($record->questions as $q) <span dir="auto">{{ $q->user?->name }}: “{{ $q->body }}”</span>@if (! $loop->last) · @endif @endforeach
    </x-ui.alert>
@endif

<div class="grid gap-3.5 md:grid-cols-2" data-update-rail>
    @foreach ([[__('annual_plans.up.part1'), [0, 1]], [__('annual_plans.up.part2'), [2, 3]]] as [$partLabel, $partSteps])
        <div class="flex flex-col gap-1.5">
            <span class="type-label text-desk-ink-3">{{ $partLabel }}</span>
            <ol class="grid grid-cols-2 gap-2">
                @foreach ($partSteps as $railStep)
                    @include('tracking::pages.annual-plans._step', ['number' => $railStep + 1, 'label' => $steps[$railStep], 'done' => $railStep < $step, 'now' => $railStep === $step])
                @endforeach
            </ol>
        </div>
    @endforeach
</div>

<x-ui.panel :data-update-step="$step">
    <div class="flex flex-col gap-4 p-5">
        @if ($readOnly)<div class="type-label border-t border-desk-line pt-3.5 text-brand-ink">{{ __('annual_plans.up.part1') }}</div>@endif
        @if ($step === 0 || $readOnly)
            @include('tracking::pages.annual-plans._update-weeks', ['readOnly' => $readOnly])
        @endif
        @if ($step === 1 || $readOnly)
            @include('tracking::pages.annual-plans._update-numbers', ['readOnly' => $readOnly])
        @endif
        @if ($readOnly)<div class="type-label border-t border-desk-line pt-3.5 text-brand-ink">{{ __('annual_plans.up.part2') }}</div>@endif
        @if ($step === 2 || $readOnly)
            @include('tracking::pages.annual-plans._update-narrative', ['readOnly' => $readOnly])
        @endif
        @if ($readOnly)
            <x-ui.alert tone="info">{{ __('annual_plans.up.send_info') }}</x-ui.alert>
        @endif
    </div>
</x-ui.panel>

<div class="sticky bottom-0 z-5 flex flex-wrap items-center gap-2.5 rounded-panel border border-panel-border bg-paper p-3 shadow-card" data-update-footer>
    @if ($step > 0)<x-ui.button tone="neutral" size="sm" type="button" wire:click="goToStep({{ $step - 1 }})">‹ {{ __('annual_plans.wf.back') }}</x-ui.button>@endif
    <x-ui.button tone="neutral" size="sm" type="button" wire:click="saveDraft" data-test="save-draft">{{ __('annual_plans.up.save_draft') }}</x-ui.button>
    <span class="min-w-0 flex-1"></span>
    @if ($missing !== [])<span class="text-xs font-bold text-status-critical" data-missing>{{ trans_choice('annual_plans.up.fields_need_attention', count($missing), ['count' => count($missing)]) }}</span>@endif
    @if ($readOnly)
        @if ($blockers !== [])
            <span class="max-w-md text-xs font-bold text-status-warn" data-send-blocked>{{ implode(' ', $blockers) }} {{ __('annual_plans.up.save_until') }}</span>
            <x-ui.button tone="primary" size="sm" type="button" :disabled="true">{{ __('annual_plans.up.send') }} ✓</x-ui.button>
        @else
            <x-ui.button tone="primary" size="sm" type="button" wire:click="sendUpdate" wire:loading.attr="disabled" wire:target="sendUpdate" data-test="send-update">{{ $record?->status === \Modules\Tracking\Enums\PlanUpdateStatus::Returned ? __('annual_plans.up.send_again') : __('annual_plans.up.send') }} ✓</x-ui.button>
        @endif
    @else
        <x-ui.button tone="primary" size="sm" type="button" wire:click="goToStep({{ $step + 1 }})" data-test="update-next">{{ __('annual_plans.up.next', ['step' => $steps[$step + 1]]) }} ›</x-ui.button>
    @endif
</div>
