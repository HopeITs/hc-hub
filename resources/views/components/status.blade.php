{{--
    The one status chip: icon + words + fill shape, never colour (DESIGN.md).

      <x-status :status="$leave->statusEnum()" />          any status enum (HR's or the hub's HasStatusTone)
      <x-status tone="wait" icon="clock" :label="__('…')" />
      <x-status tone="warn" icon="pause-circle">On hold</x-status>

    tone: hc-hr's five — work (solid ink) | done (surface) | attn (ink outline) | stop (dashed)
          | wait (card + line) — or the hub's (App\Enums\StatusTone): active → work, good → done,
          warn → attn, neutral → stop, critical → late (a red pill; a refusal with the x-circle
          icon is stop). A hub tone keeps its own name in data-tone.
    icon: a line-icon name (<x-ic>) or a Heroicon name (drawn as its line icon where there is
          one); defaults to the tone's own icon.
    label: the words; the slot is used when no label is given.
    An explicit tone / icon / label overrides what :status supplies.
    Since phase 8 of the UI unification this is also the hub's chip (x-ui.chip is gone).
--}}
@props(['status' => null, 'tone' => null, 'icon' => null, 'label' => null])

@php
    use App\Enums\StatusTone as HubTone;
    use App\Support\LineIcons;
    use Modules\Hr\Support\Status\StatusTone;

    if ($status instanceof \Modules\Hr\Support\Status\HasStatusTone || $status instanceof \App\Enums\Concerns\HasStatusTone) {
        $tone ??= $status->tone();
        $icon ??= $status->icon();
        $label ??= $status->label();
    }

    $hubTone = $tone instanceof HubTone ? $tone : (is_string($tone) ? HubTone::tryFrom($tone) : null);

    if ($hubTone !== null) {
        $icon ??= $hubTone->icon();
        $shape = $hubTone->hcChip($icon);
        $dataTone = $hubTone->value;
    } else {
        $tone = $tone instanceof StatusTone ? $tone : (StatusTone::tryFrom((string) $tone) ?? StatusTone::Wait);
        $icon ??= $tone->defaultIcon();
        $shape = $tone->value;
        $dataTone = $tone->value;
    }

    $lineIcon = LineIcons::resolve($icon);
@endphp

<span {{ $attributes->class(['hc-chip', 'hc-chip--'.$shape]) }} data-tone="{{ $dataTone }}" data-icon="{{ $icon }}">@if ($lineIcon)<x-ic :name="$lineIcon" />@else<flux:icon :icon="$icon" variant="micro" class="size-[1em] shrink-0" aria-hidden="true" />@endif<span class="min-w-0 truncate">{{ $label ?? $slot }}</span></span>
