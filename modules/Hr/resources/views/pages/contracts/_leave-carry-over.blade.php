{{--
    HR's answer after a gap of more than 30 days (2027 rules R10): bring the
    previous contract's unused annual leave across, or start from zero.
    Shared by the contract form, the renew dialog and the hire conversion.

    @param array  $question  ['gapDays' => int, 'carryDays' => float]
    @param string $wireModel the Livewire property the answer is bound to
    @param string $name      the radio group's name
--}}
@php
    $days = rtrim(rtrim(number_format((float) $question['carryDays'], 2, '.', ''), '0'), '.');
    $choiceCard = 'rounded-md border border-panel-border transition peer-checked:border-primary peer-checked:bg-secondary-soft/60 peer-focus-visible:ring-2 peer-focus-visible:ring-primary dark:peer-checked:border-brand dark:peer-checked:bg-surface-2';
@endphp

<fieldset class="mt-4 min-w-0" aria-describedby="{{ $name }}_hint" data-leave-carry-over>
    <legend class="form-label">{{ __('hr_contracts.leave_carry_over.label') }} <span class="form-required" aria-hidden="true">*</span></legend>
    <p id="{{ $name }}_hint" class="mb-2 text-sm text-secondary-medium dark:text-ink-muted">{{ __('hr_contracts.leave_carry_over.gap', ['gap' => $question['gapDays']]) }}</p>
    <div class="grid gap-2 sm:grid-cols-2">
        @foreach (['carry' => __('hr_contracts.leave_carry_over.carry', ['days' => $days]), 'reset' => __('hr_contracts.leave_carry_over.reset')] as $value => $label)
            <label class="min-w-0 cursor-pointer" wire:key="{{ $name }}-{{ $value }}">
                <input type="radio" class="peer sr-only" name="{{ $name }}" value="{{ $value }}" wire:model.live="{{ $wireModel }}">
                <span class="flex min-h-11 items-center p-3 text-sm font-semibold {{ $choiceCard }}">{{ $label }}</span>
            </label>
        @endforeach
    </div>
    @error($wireModel)
        <p class="form-error"><flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />{{ $message }}</p>
    @enderror
</fieldset>
