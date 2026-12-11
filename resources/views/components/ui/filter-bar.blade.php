@props([
    'chips' => [],
    'clear' => 'clearFilters',
    'moreActive' => 0,
])

{{-- The one filter bar (plan task 2.11): search, up to three inline filters,
     "More filters" for the rest, then a chip for every active filter and a
     "Clear all filters" button. It replaces the three older patterns (the
     x-desk.register filter slot on its own, a lone header-filter-select row
     and the applicants filter partial) and lives inside the x-desk.register
     `filters` slot, whose bar wraps, so this root adds no box of its own.

     Slots: `search` (an x-desk.register-search), the default slot (the inline
     filters, at most three), `more` (everything else; opens by itself when
     `moreActive` is above zero, and the toggle counts it).
     Props: `chips` = [['label' => 'Program', 'value' => 'Education', 'clear' => 'program'], ...],
     a chip's `clear` = the Livewire property it empties; `clear` = the Livewire action that resets every filter. --}}
@php
    $chips = collect($chips)->filter(fn (array $chip): bool => ($chip['value'] ?? '') !== '')->values();
@endphp

<div class="contents" data-filter-bar>
    @isset($search)
        {{ $search }}
    @endisset

    {{ $slot }}

    @isset($more)
        <div class="contents" x-data="{ open: @js($moreActive > 0) }">
            <x-button variant="quiet" :loading="false" size="sm" icon="adjustments-horizontal" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" data-test="more-filters-button">
                {{ __('common.more_filters') }}
                @if ($moreActive > 0)
                    <span class="hc-tag hc-tag--soft" data-more-count>{{ $moreActive }}</span>
                @endif
            </x-button>

            <div class="contents" x-show="open" x-cloak data-filter-more>
                {{ $more }}
            </div>
        </div>
    @endisset

    @if ($chips->isNotEmpty())
        <div class="flex w-full basis-full flex-wrap items-center gap-2" role="group" aria-label="{{ __('common.active_filters') }}" data-filter-chips>
            @foreach ($chips as $chip)
                <x-button variant="quiet"
                    size="sm"
                    icon:trailing="x-mark"
                    wire:click="$set('{{ $chip['clear'] }}', '')"
                    :aria-label="__('common.remove_filter', ['label' => $chip['label'], 'value' => $chip['value']])"
                    data-filter-chip
                >
                    <span class="text-secondary-medium dark:text-ink-muted">{{ $chip['label'] }}:</span> {{ $chip['value'] }}
                </x-button>
            @endforeach

            <x-button size="sm" variant="ghost" wire:click="{{ $clear }}" data-filter-clear-all>{{ __('common.clear_all_filters') }}</x-button>
        </div>
    @endif
</div>
