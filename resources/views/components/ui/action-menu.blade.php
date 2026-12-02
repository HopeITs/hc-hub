@props(['label' => null, 'iconOnly' => false])

@php
    $label ??= __('ui.more_actions');
@endphp

{{-- The "More" menu. Rule: a header shows at most 1 primary and 2 secondary buttons; everything else
     goes here, destructive items last (the `danger` slot, after a divider, in the danger tone). Flux's
     menu gives arrow-key navigation, Esc to close and focus back on the trigger. Items are
     <flux:menu.item> (add variant="danger" to a destructive one). --}}
<flux:dropdown position="bottom" align="end" data-action-menu>
    @if ($iconOnly)
        {{-- Table rows: a quiet icon-only trigger (label read by screen readers and shown as a tooltip). --}}
        <x-ui.button tone="ghost" size="sm" icon="ellipsis-horizontal" :aria-label="$label" {{ $attributes }} />
    @else
        <x-ui.button icon="ellipsis-horizontal" icon:trailing="chevron-down" {{ $attributes }}>{{ $label }}</x-ui.button>
    @endif
    <flux:menu>
        {{ $slot }}
        @isset($danger)
            {{-- Inside a Livewire page an empty slot still carries morph marker comments. --}}
            @if (trim((string) preg_replace('/<!--.*?-->/s', '', (string) $slot)) !== '')
                <flux:menu.separator />
            @endif
            {{ $danger }}
        @endisset
    </flux:menu>
</flux:dropdown>
