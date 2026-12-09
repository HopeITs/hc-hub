@props(['variant' => 'secondary', 'href' => null, 'type' => 'button'])

{{-- HR's button (hc-hr .hc-btn): variant primary (red), quiet (grey) or secondary (outlined). A link with `href`. --}}
@if ($href !== null)
    <a href="{{ $href }}" data-variant="{{ $variant }}" {{ $attributes->class('hr-btn') }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" data-variant="{{ $variant }}" {{ $attributes->class('hr-btn') }}>{{ $slot }}</button>
@endif
