{{--
    Empty / filtered-empty / error panel: hc-hr's x-center-empty-state, and the hub's only empty state
    (phase 8 folded x-ui.empty-state into it). Dashed line border, ink-3 icon, one bold line, one action.

    variant: empty (default) | filtered | error — error is an alert, the others a polite status.
    title: the bold line. description: optional help line under it.
    icon: a line-icon or Heroicon name (drawn as hc-hr's line icon where there is one); slot `icon` replaces it.
    slot `action`: the button or link under the text.
    Inside a card the box sits inset (ui-hr.css section 7), so its dashed edge never doubles the card's own.
    Every icon is one size and weight, whichever set draws it (user decision 2026-12-21): 36px on a
    1.5 stroke, as Flux's outline icons. x-ic's own size-[1em] would win over size-9, hence size-9!.
--}}
@props(['title', 'description' => null, 'variant' => 'empty', 'icon' => 'inbox'])

@php
    $variant = in_array($variant, ['empty', 'filtered', 'error'], true) ? $variant : 'empty';
    $isError = $variant === 'error';
    $lineIcon = is_string($icon) ? \App\Support\LineIcons::resolve($icon) : null;
@endphp

<div
    data-ui-empty
    {{ $attributes->class(['flex min-h-64 items-center justify-center rounded-surface border-[1.5px] border-dashed border-line-strong bg-card p-[clamp(1.5rem,4vw,3rem)] text-center']) }}
    role="{{ $isError ? 'alert' : 'status' }}"
    aria-live="{{ $isError ? 'assertive' : 'polite' }}"
    data-state="{{ $variant }}"
>
    <div class="max-w-sm">
        <span class="mx-auto flex size-14 items-center justify-center text-ink-3 [&_svg]:size-9! [&_svg]:[stroke-width:1.5]" aria-hidden="true" data-ui-empty-icon>
            @if (isset($icon) && $icon instanceof \Illuminate\View\ComponentSlot)
                {{ $icon }}
            @elseif ($lineIcon !== null)
                <x-ic :name="$lineIcon" class="size-9!" />
            @else
                <flux:icon :name="$icon" class="size-9" />
            @endif
        </span>
        <h2 class="mt-2 text-h4 font-bold text-ink" data-ui-empty-heading>{{ $title }}</h2>
        @if ($description !== null)
            <p class="mt-1.5 text-body text-ink-2" data-ui-empty-body>{{ $description }}</p>
        @endif
        @isset($action)
            <div class="mt-5 flex justify-center">{{ $action }}</div>
        @endisset
    </div>
</div>
