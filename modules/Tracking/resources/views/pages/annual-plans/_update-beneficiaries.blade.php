{{-- Beneficiaries Reached: one row for the centre; "with a disability" is counted inside male and female, never more than the total. --}}
@php $missingRing = 'rounded-lg ring-2 ring-primary'; @endphp
<div class="flex flex-col gap-2" data-beneficiaries>
    <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_beneficiaries') }}</span>
    @unless ($readOnly)<p class="text-xs text-desk-ink-3">{{ __('annual_plans.up.beneficiaries_help') }}</p>@endunless
    <x-ui.data-table :caption="__('annual_plans.up.section_beneficiaries')">
        <x-slot:head>
            <th>{{ __('annual_plans.up.col_centre') }}</th>
            <th>{{ __('annual_plans.up.male') }}</th>
            <th>{{ __('annual_plans.up.female') }}</th>
            <th>{{ __('annual_plans.up.total') }}</th>
            <th>{{ __('annual_plans.up.with_disability') }}</th>
        </x-slot:head>
        <tr>
            <x-ui.data-table.cell :label="__('annual_plans.up.col_centre')"><span class="font-semibold" dir="auto">{{ $this->location->label() }}</span></x-ui.data-table.cell>
            @foreach (['males' => 'male', 'females' => 'female'] as $field => $word)
                <x-ui.data-table.cell :label="__('annual_plans.up.'.$word)">
                    <x-ui.form-input type="number" min="0" wire:model.live.debounce.400ms="draft.{{ $field }}" :label="__('annual_plans.up.'.$word)" :disabled="$readOnly" :class="'w-24 '.($this->isMissing($field) ? $missingRing : '')" compact hide-label />
                </x-ui.data-table.cell>
            @endforeach
            <x-ui.data-table.cell :label="__('annual_plans.up.total')"><b class="tabular-nums" data-beneficiaries-total>{{ $total }}</b></x-ui.data-table.cell>
            <x-ui.data-table.cell :label="__('annual_plans.up.with_disability')">
                <div class="flex flex-col gap-1">
                    <x-ui.form-input type="number" min="0" wire:model.live.debounce.400ms="draft.with_disability" :label="__('annual_plans.up.with_disability')" :disabled="$readOnly" :class="'w-24 '.($this->isMissing('with_disability') || $this->isMissing('disability_total') ? $missingRing : '')" compact hide-label />
                    @if ($this->isMissing('disability_total'))<span class="block text-xs font-bold text-status-critical">{{ __('annual_plans.up.disability_over_total') }}</span>@endif
                </div>
            </x-ui.data-table.cell>
        </tr>
    </x-ui.data-table>
</div>
