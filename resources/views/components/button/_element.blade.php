{{-- The element of <x-button>, @included by components/button.blade.php (twice: with and without its tooltip). --}}
@if ($href)
    {{-- On a link, "target" is the HTML target ("_blank" opens a new tab), not a wire:target. --}}
    <a href="{{ $href }}" @if ($target) target="{{ $target }}" @if ($target === '_blank' && ! $attributes->has('rel')) rel="noopener" @endif @endif @if ($ariaLabel !== null && $ariaLabel !== '') aria-label="{{ $ariaLabel }}" @endif {{ $attributes->merge(['class' => $classes, 'wire:navigate' => true]) }}>
        @if ($lineIcon)<x-ic :name="$lineIcon" />@elseif ($icon)<flux:icon :icon="$icon" variant="micro" class="size-[1em] shrink-0" />@endif
        @if ($isAdd || $reveals)<span class="hc-reveal-label">{{ $words }}</span>@elseif (! $iconOnly) {{ $words }} @endif
        @if ($trailingLineIcon)<x-ic :name="$trailingLineIcon" class="rtl:-scale-x-100" />@elseif ($iconTrailing)<flux:icon :icon="$iconTrailing" variant="micro" class="size-[1em] shrink-0 rtl:-scale-x-100" />@endif
    </a>
@else
    <button
        @if ($loading)
            wire:loading.attr="disabled"
            wire:loading.delay.none.attr="aria-busy"
            @if ($target) wire:target="{{ $target }}" @endif
        @endif
        @if ($ariaLabel !== null && $ariaLabel !== '') aria-label="{{ $ariaLabel }}" @endif
        {{ $attributes->merge(['class' => $classes, 'type' => $type]) }}
    >
        @if ($loading)
            <span class="hc-spin" wire:loading @if ($target) wire:target="{{ $target }}" @endif aria-hidden="true"></span>
            <span class="sr-only" wire:loading @if ($target) wire:target="{{ $target }}" @endif role="status">{{ __('common.loading') }}</span>
            @if ($lineIcon)<x-ic :name="$lineIcon" wire:loading.remove :wire:target="$target" />@elseif ($icon)<flux:icon :icon="$icon" variant="micro" class="size-[1em] shrink-0" wire:loading.remove :wire:target="$target" />@endif
        @elseif ($lineIcon)
            <x-ic :name="$lineIcon" />
        @elseif ($icon)
            <flux:icon :icon="$icon" variant="micro" class="size-[1em] shrink-0" />
        @endif
        @if ($isAdd || $reveals)<span class="hc-reveal-label">{{ $words }}</span>@elseif (! $iconOnly) {{ $words }} @endif
        @if ($trailingLineIcon)<x-ic :name="$trailingLineIcon" class="rtl:-scale-x-100" />@elseif ($iconTrailing)<flux:icon :icon="$iconTrailing" variant="micro" class="size-[1em] shrink-0 rtl:-scale-x-100" />@endif
    </button>
@endif
