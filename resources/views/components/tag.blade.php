{{--
    A small square tag beside a status or a title: a word that is not a status (a type, a group,
    a count, a category enum).

    variant: act  (solid red — waits on the viewer)
             late (solid red — overdue)
             rush (red outline — urgent, soon)
             soft (surface fill — neutral facts: "Auto-renew", a category)
             ink | line | dashed (hub additions: solid ink, ink outline, dashed grey)
    tone:    instead of variant, the hub's StatusTone (or its value): active → ink, good → soft,
             warn → line, neutral → dashed, critical → late. Kept in data-tone.
    icon: a line-icon name (<x-ic>) or a Heroicon name; act/late/rush default to
          alert / flame / clock, the others have none (a hub tone has none unless given).
    label: the words; the slot is used when no label is given.
    Since phase 8 of the UI unification this is also the hub's tag (x-ui.tag is gone).
--}}
@props(['variant' => 'soft', 'tone' => null, 'icon' => null, 'label' => null])

@php
    use App\Enums\StatusTone as HubTone;

    $hubTone = $tone === null ? null : ($tone instanceof HubTone ? $tone : (HubTone::tryFrom((string) $tone) ?? HubTone::Neutral));

    if ($hubTone !== null) {
        $variant = $hubTone->hcTag($icon);
    } else {
        $variant = in_array($variant, ['act', 'late', 'rush', 'soft', 'ink', 'line', 'dashed'], true) ? $variant : 'soft';
        $icon ??= ['act' => 'alert', 'late' => 'flame', 'rush' => 'clock'][$variant] ?? null;
    }

    $lineIcon = App\Support\LineIcons::resolve($icon);
@endphp

<span {{ $attributes->class(['hc-tag', 'hc-tag--'.$variant]) }} data-variant="{{ $variant }}"@if ($hubTone !== null) data-tone="{{ $hubTone->value }}"@endif>@if ($lineIcon)<x-ic :name="$lineIcon" />@elseif ($icon)<flux:icon :icon="$icon" variant="micro" class="size-[1em] shrink-0" aria-hidden="true" />@endif<span>{{ $label ?? $slot }}</span></span>
