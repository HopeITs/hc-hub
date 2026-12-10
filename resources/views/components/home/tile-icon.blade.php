{{--
    A home tile's icon: the Desk sprite's drawing of that name (x-desk.icon, the one the sidebar uses) when
    there is one, otherwise the line icon of that name (x-home.ic, hc-hr's set; unknown names fall back to a dot).
--}}
@props(['name' => 'file'])

@if (array_key_exists($name, \App\Support\Desk\Icons::Paths))
    <x-desk.icon :name="$name" {{ $attributes }} />
@else
    <x-home.ic :name="$name" {{ $attributes }} />
@endif