@props(['icon', 'title', 'description' => null, 'selected' => null, 'layout' => 'row'])

@php
    if (! in_array($layout, ['row', 'tile'], true)) {
        throw new InvalidArgumentException("Unknown option-card layout [{$layout}]; use 'row' or 'tile'.");
    }
@endphp

{{-- Selectable card for wizard choices. Selected state keys on aria-pressed or aria-checked (set by the caller). --}}
<button type="button" class="option-card" data-layout="{{ $layout }}"
    @if (! is_null($selected)) aria-pressed="{{ $selected ? 'true' : 'false' }}" @endif
    {{ $attributes }}>
    <span class="option-card-icon" aria-hidden="true"><flux:icon :name="$icon" class="size-6" /></span>
    <span class="option-card-text">
        <span class="option-card-title">{{ $title }}</span>
        @if ($description)
            <span class="option-card-description">{{ $description }}</span>
        @endif
    </span>
    @if ($layout === 'row')
        <flux:icon.check class="option-card-check" aria-hidden="true" />
    @endif
</button>
