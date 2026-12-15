{{--
    The one button (hc-hr's x-button; since phase 8 of the UI unification also every button
    that was x-ui.button or flux:button).

      <x-button wire:click="save">{{ __('common.save') }}</x-button>
      <x-button variant="outline" size="sm" :href="route('…')">…</x-button>
      <x-button variant="ghost" icon="trash" :label="__('common.delete')" wire:click="remove(1)" />

    variant: primary (red fill — the one main action) | outline (card + ink border)
             | quiet (surface fill) | ghost (no fill until hover) | ink (solid ink: a neutral
             confirmation's action) | danger (a red word) | link (underlined text)
    size:    sm | md (default) | lg — 44px minimum on touch screens at every size.
             icon: a square icon-only button (as sm/md with no words).
    href:    renders a link (wire:navigate by default; pass :wire:navigate="false" for a download
             or a full page load)
    type:    button (default) | submit | reset
    icon:    optional leading icon: a line-icon name (<x-ic>), or a Heroicon name, which shows as
             its line icon when it has one (App\Support\LineIcons::HEROICONS) and as the Heroicon
             otherwise. icon="plus" is an "add": a red square with "+" only, whatever the variant,
             that opens on hover or keyboard focus to show its words (hc-btn--reveal); the words
             stay in the page for screen readers.
             Every other button with an icon and words is a square with its icon too, and opens
             the same way to show its words (2026-12-15, the user: every button in the site);
             a link-style, full-width or large button stays open, and :reveal="false" opts out.
    icon:trailing: an icon after the words (an arrow), flipped in RTL.
    label:   the words of an icon-only button (its aria-label and tooltip); a button with an icon
             and no words must have a label or an aria-label.
    tooltip: a size="icon" button shows its label as a tooltip; :tooltip="false" opts out, a string
             replaces it. (A smaller icon-only button often triggers a menu, so it has none.)
    full:    true for full width
    loading: true (default) — while Livewire works on this button's action the
             button is disabled and aria-busy, and a spinner replaces the icon.
             target: on a button, the wire:target to watch; defaults to the method in wire:click,
             otherwise any request of the component (as the old primary-button did).
             On a link (href), the HTML target: target="_blank" opens a new tab.
--}}
@props([
    'variant' => 'primary',
    'size' => 'md',
    'href' => null,
    'type' => 'button',
    'icon' => null,
    'full' => false,
    'loading' => true,
    'target' => null,
    'label' => null,
    'tooltip' => true,
    'reveal' => true,
])

@php
    $variant = in_array($variant, ['primary', 'outline', 'quiet', 'ghost', 'ink', 'danger', 'link'], true) ? $variant : 'primary';

    if (! in_array($size, ['sm', 'md', 'lg', 'icon'], true)) {
        throw new InvalidArgumentException("Unknown x-button size [{$size}].");
    }

    $iconTrailing = $attributes->get('icon:trailing');
    $attributes = $attributes->except(['icon:trailing', 'icon:variant']);

    // A plain-text label sits in <bdi> so a Latin run in an Arabic label ("تصدير CSV") keeps its own direction.
    $slotText = trim((string) $slot);
    $words = $slotText !== '' && ! str_contains($slotText, '<') ? new Illuminate\Support\HtmlString('<bdi>'.e($slotText).'</bdi>') : $slot;

    $squareIcon = $size === 'icon';
    $iconOnly = $squareIcon || ($slotText === '' && $icon !== null);
    $size = $size === 'icon' ? 'md' : $size;
    $ariaLabel = $label ?? $attributes->get('aria-label');

    if ($iconOnly && ($ariaLabel === null || $ariaLabel === '')) {
        throw new InvalidArgumentException('An icon-only x-button needs a label or aria-label.');
    }

    // An "add" (icon plus): a red square with "+" that opens on hover to show its words.
    $isAdd = $icon === 'plus';
    if ($isAdd && $slotText === '') {
        $words = $ariaLabel;
    }

    // Any other button with an icon and words: a square at rest that opens to show its words.
    $reveals = ! $isAdd && $reveal && $icon !== null && ! $iconOnly && ! $full && $variant !== 'link' && $size !== 'lg';

    // A disabled button takes no pointer events, so it gets no tooltip: the reason sits on its wrapper.
    $tooltipText = $squareIcon && ! $isAdd && $tooltip !== false && ! $attributes->get('disabled') ? (is_string($tooltip) ? $tooltip : $ariaLabel) : null;

    $lineIcon = App\Support\LineIcons::resolve($icon);
    $trailingLineIcon = App\Support\LineIcons::resolve($iconTrailing);

    $classes = collect(['hc-btn', $isAdd ? 'hc-btn--add hc-btn--reveal' : 'hc-btn--'.$variant])
        ->when($size !== 'md', fn ($c) => $c->push('hc-btn--'.$size))
        ->when($iconOnly && ! $isAdd, fn ($c) => $c->push('hc-btn--icon'))
        ->when($reveals, fn ($c) => $c->push('hc-btn--reveal'))
        ->when($full, fn ($c) => $c->push('w-full'))
        ->implode(' ');

    $click = $attributes->wire('click')->value();
    $target ??= $click ? (string) str($click)->before('(')->trim() : null;
    $attributes = $attributes->except('aria-label');
@endphp

@if ($tooltipText !== null)
    <x-ui.tooltip :content="$tooltipText">
        @include('components.button._element')
    </x-ui.tooltip>
@else
    @include('components.button._element')
@endif
