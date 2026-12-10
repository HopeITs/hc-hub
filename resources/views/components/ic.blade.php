{{--
    One small line-icon set for statuses, tags and buttons (24px grid, 2px
    stroke, currentColor). Decorative: the words next to it carry the meaning.
    <x-ic name="check" />  — unknown names fall back to a plain circle.
--}}
@props(['name' => 'dot'])

@php
    $paths = \App\Support\LineIcons::PATHS;
    $fill = in_array($name, ['play', 'bolt', 'dot'], true) ? 'currentColor' : 'none';
@endphp

<svg {{ $attributes->merge(['class' => 'size-[1em] shrink-0']) }} viewBox="0 0 24 24" fill="{{ $fill }}" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" data-icon="{{ $name }}">{!! $paths[$name] ?? $paths['dot'] !!}</svg>
