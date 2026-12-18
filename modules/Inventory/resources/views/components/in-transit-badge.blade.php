@props(['item'])

{{--
    "In transit to {city}" for an asset whose open line sits on an in-transit
    transfer (Asset::inTransitItem with transfer.toCity loaded). Draws nothing
    when there is no such line, so a page prints it unconditionally.
--}}
@if ($item !== null)
    <x-tag tone="active" icon="truck" {{ $attributes }} data-in-transit>{{ __('inventory.transfers.badge.in_transit_to', ['city' => $item->transfer?->toCity?->name ?? '—']) }}</x-tag>
@endif
