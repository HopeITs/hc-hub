@props(['for' => null, 'required' => false])

{{-- HR's bold field label (hc-hr components/input-label); a required field gets a red star and a spoken "required". --}}
<label @if ($for !== null) for="{{ $for }}" @endif {{ $attributes->class('hr-label') }}>
    {{ $slot }}
    @if ($required)
        <span class="ms-1 text-status-critical" aria-hidden="true">*</span>
        <span class="sr-only">({{ __('common.required') }})</span>
    @endif
</label>
