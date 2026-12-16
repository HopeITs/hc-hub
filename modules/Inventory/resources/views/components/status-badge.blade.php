@props(['status'])

{{--
    An asset's status as a word in a tinted chip. One tone per status; the
    match has no default, so a new case fails here until it is given one.
--}}
@php
    $tone = match ($status) {
        \Modules\Inventory\Enums\AssetStatus::InUse => \App\Enums\StatusTone::Active,
        \Modules\Inventory\Enums\AssetStatus::InStock => \App\Enums\StatusTone::Good,
        \Modules\Inventory\Enums\AssetStatus::Broken => \App\Enums\StatusTone::Warn,
        \Modules\Inventory\Enums\AssetStatus::Missing => \App\Enums\StatusTone::Critical,
        \Modules\Inventory\Enums\AssetStatus::Disposed => \App\Enums\StatusTone::Neutral,
        \Modules\Inventory\Enums\AssetStatus::Sold => \App\Enums\StatusTone::Neutral,
    };
@endphp

<x-ui.enum-badge :case="$status" :label="$status->label()" :tone="$tone" {{ $attributes }} data-asset-status="{{ $status->value }}" />
