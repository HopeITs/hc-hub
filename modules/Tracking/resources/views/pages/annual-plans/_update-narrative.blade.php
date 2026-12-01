{{-- Part 2, step 3: the five narrative sections (the same for every program) and one beneficiaries row for the centre. --}}
@php
    $total = (int) ($draft['males'] ?: 0) + (int) ($draft['females'] ?: 0);
    $missingRing = 'rounded-lg ring-2 ring-primary ring-offset-4';
@endphp

<div class="flex flex-col gap-4" data-update-narrative>
    <div>
        <h3 class="text-lg font-bold">3. {{ __('annual_plans.up.narrative_title') }}</h3>
        @unless ($readOnly)<p class="text-sm text-desk-ink-2">{{ __('annual_plans.up.narrative_help') }}</p>@endunless
    </div>

    @foreach (['activities_implemented' => 'done', 'challenges' => 'challenges', 'next_month' => 'next'] as $field => $key)
        @if ($field === 'challenges')
            @include('tracking::pages.annual-plans._update-beneficiaries', ['readOnly' => $readOnly, 'total' => $total])
        @endif
        <x-ui.form-textarea
            wire:model.live.blur="draft.{{ $field }}"
            :label="__('annual_plans.up.section_'.$key)"
            :placeholder="__('annual_plans.up.section_'.$key.'_hint')"
            :disabled="$readOnly"
            :class="$this->isMissing($field) ? $missingRing : ''"
            dir="auto"
            wire:key="narrative-{{ $field }}"
        />
    @endforeach
    <div class="flex flex-col gap-2">
        <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_accountability') }}</span>
        <x-ui.alert tone="info">{{ __('annual_plans.up.accountability_locked') }}@if (filled($record?->accountability)) <span class="mt-1.5 block text-desk-ink" dir="auto">{{ $record->accountability }}</span>@endif</x-ui.alert>
    </div>
</div>
