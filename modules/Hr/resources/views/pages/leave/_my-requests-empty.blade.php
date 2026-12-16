{{-- The table's empty state (hc-hr's HasScreenListStates): nothing yet, nothing in this tab, or nothing for the search/filters. --}}
@php
    $tableNarrowed = trim($globalSearch) !== '' || array_filter($search) !== [];
    $tabOnly = $tab !== 'all' && ! $tableNarrowed;
    $canCreate = $this->canRequestForSelf();
@endphp
@if ($tabOnly || $tableNarrowed)
    <x-center-empty-state variant="filtered" :title="$tabOnly ? __('hr_leave.my.empty.tab_title') : __('hr_leave.my.empty.filtered_title')" :description="$tabOnly ? __('hr_leave.my.empty.tab_help') : __('hr_leave.my.empty.filtered_help')">
        <x-slot:action>
            <button type="button" wire:click="clearAllFilters" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg bg-primary px-5 text-sm font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('hr_leave.my.empty.clear') }}</button>
        </x-slot:action>
    </x-center-empty-state>
@else
    <x-center-empty-state :title="__('hr_leave.my.empty.title')" :description="$canCreate ? __('hr_leave.my.empty.help') : __('hr_leave.my.empty.help_readonly')">
        @if ($canCreate)
            <x-slot:action>
                <button type="button" wire:click="openRequestForm" class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg bg-primary px-5 text-sm font-semibold text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('hr_leave.my.request') }}</button>
            </x-slot:action>
        @endif
    </x-center-empty-state>
@endif
