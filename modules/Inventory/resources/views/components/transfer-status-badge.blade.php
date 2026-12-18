@props(['status'])

{{--
    A transfer's status as a word in a tinted chip. TransferStatus is not a
    HasStatusTone enum, so the tones are given here; the match has no
    default, so a new case fails here until it is given one.
--}}
@php
    $tone = match ($status) {
        \Modules\Inventory\Enums\TransferStatus::Draft => \App\Enums\StatusTone::Neutral,
        \Modules\Inventory\Enums\TransferStatus::InTransit => \App\Enums\StatusTone::Active,
        \Modules\Inventory\Enums\TransferStatus::Received => \App\Enums\StatusTone::Good,
        \Modules\Inventory\Enums\TransferStatus::Cancelled => \App\Enums\StatusTone::Neutral,
    };
@endphp

<x-ui.enum-badge :case="$status" :label="$status->label()" :tone="$tone" {{ $attributes }} data-transfer-status="{{ $status->value }}" />
