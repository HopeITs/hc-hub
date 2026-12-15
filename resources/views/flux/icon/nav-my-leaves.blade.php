@blaze(fold: true)

{{-- hc-hr's "My leaves" door (its components/icons/my-leaves): a filled drawing, so every variant is the same. --}}

@props([
    'variant' => 'outline',
])

@php
$classes = Flux::classes('shrink-0')
    ->add(match($variant) {
        'mini' => '[:where(&)]:size-5',
        'micro' => '[:where(&)]:size-4',
        default => '[:where(&)]:size-6',
    });
@endphp

<svg
    {{ $attributes->class($classes) }}
    data-flux-icon
    xmlns="http://www.w3.org/2000/svg"
    viewBox="0 0 22.2 22.2"
    fill="currentColor"
    aria-hidden="true"
    data-slot="icon"
>
  <path d="M21.34,19.2h-2.32V1.91c0-.47-.36-.76-1.1-.86-1.52-.23-3.09-.38-4.6-.52-1.51-.14-3.07-.29-4.52-.51-.26-.06-.55,0-.79.2-.24.19-.38.45-.38.71v.16h-3.61c-.38,0-.82.45-.82.82v17.29H.87c-.47,0-.85.53-.87.89-.02.32.2.65.32.78l.24.23h7.06v.16c0,.26.14.52.38.71.19.15.41.23.59.23.05,0,.09,0,.13-.02l9.32-1.08h3.4c.49-.1.79-.52.74-1.03-.05-.49-.41-.87-.85-.87ZM17.12,19.29l-7.59.87V2.03l7.59.85v16.42ZM7.63,2.99v16.22h-2.53V2.99h2.53Z"/>
  <path d="M11.32,12.66c.56,0,.98-.56.98-1.34s-.41-1.34-.98-1.34-.98.56-.98,1.34.41,1.34.98,1.34Z"/>
</svg>
