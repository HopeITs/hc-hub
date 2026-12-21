@props(['status'])

{{--
    A SIM line's status as a word in a tinted chip. SimStatus is not a
    HasStatusTone enum, so the tones are given here; the match has no default,
    so a new case fails here until it is given one.
--}}
@php
    $tone = match ($status) {
        \Modules\Inventory\Enums\SimStatus::Active => \App\Enums\StatusTone::Active,
        \Modules\Inventory\Enums\SimStatus::Hybrid => \App\Enums\StatusTone::Good,
        \Modules\Inventory\Enums\SimStatus::Suspended => \App\Enums\StatusTone::Warn,
        \Modules\Inventory\Enums\SimStatus::Cancelled => \App\Enums\StatusTone::Neutral,
    };
@endphp

<x-ui.enum-badge :case="$status" :label="$status->label()" :tone="$tone" {{ $attributes }} data-sim-status="{{ $status->value }}" />
