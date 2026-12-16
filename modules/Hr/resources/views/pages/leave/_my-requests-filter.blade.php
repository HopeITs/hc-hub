{{-- A column filter in the table header (hc-hr's livewire-tables select search): leave type or days/hours. hc-hr draws no arrow (its arrow image never resolves), so neither does this. --}}
<div class="px-3 py-1">
    <select wire:model.live="search.{{ $code }}" aria-label="{{ $labels[$code] }}" data-leave-filter="{{ $code }}"
        class="h-8 min-w-full me-auto appearance-none rounded-inset border border-neutral-200 bg-white px-2 py-1 text-base font-normal text-black shadow-e1 outline-hidden transition ease-in-out focus:border-secondary-medium">
        <option value="">&mdash;</option>
        @if ($code === 'type')
            @foreach ($this->typeOptions as $id => $name)
                <option value="{{ $id }}" wire:key="filter-type-{{ $id }}">{{ $name }}</option>
            @endforeach
        @else
            <option value="hour">{{ __('hr_leave.my.unit.hour') }}</option>
            <option value="day">{{ __('hr_leave.my.unit.day') }}</option>
        @endif
    </select>
</div>
