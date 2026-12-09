@props(['label'])

{{-- HR's checkbox row (hc-hr components/checkbox); every attribute lands on the <input>. --}}
<label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-body font-medium text-ink">
    <input type="checkbox" {{ $attributes->class('hr-check') }}>
    <span>{{ $label }}</span>
</label>
