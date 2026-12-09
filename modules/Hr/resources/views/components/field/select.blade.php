@props(['label', 'required' => false, 'placeholder' => null, 'hint' => null, 'id' => null])

@php
    /*
     * An HR native select (hc-hr .hc-field, no select2): bold label, the
     * options from the slot after an optional empty placeholder, hint and the
     * inline error line. Every attribute but `class` lands on the <select>.
     */
    $model = (string) $attributes->wire('model')->value();
    $id ??= 'hr-'.substr(md5($model.'|'.$label), 0, 10);
    $invalid = $model !== '' && $errors->has($model);
    $describedBy = collect([$hint !== null ? $id.'-hint' : null, $id.'-error'])->filter()->implode(' ');
@endphp

<div @class([$attributes->get('class')])>
    <x-hr::field.label :for="$id" :required="$required">{{ $label }}</x-hr::field.label>
    <select id="{{ $id }}" {{ $attributes->except('class')->class('hr-field') }} @if ($required) aria-required="true" @endif aria-invalid="{{ $invalid ? 'true' : 'false' }}" aria-describedby="{{ $describedBy }}">
        @if ($placeholder !== null)
            <option value="">{{ $placeholder }}</option>
        @endif
        {{ $slot }}
    </select>
    @if ($hint !== null)
        <p id="{{ $id }}-hint" class="hr-hint">{{ $hint }}</p>
    @endif
    <x-hr::field.error :name="$model" :id="$id.'-error'" />
</div>
