@props(['name', 'id' => null])

{{-- HR's inline error line (hc-hr components/error-span), read from the bag under `name`. Kept in the DOM while empty so it is announced when it fills. --}}
<span @if ($id !== null) id="{{ $id }}" @endif role="alert" aria-live="polite" {{ $attributes->class('hr-err') }}>{{ $errors->first($name) }}</span>
