@props(['label', 'type' => 'text', 'required' => false, 'hint' => null, 'suffix' => null, 'id' => null])

@php
    /*
     * An HR text, date, number or phone field (hc-hr .hc-field): bold label,
     * native input, hint and the inline error line. Every attribute but
     * `class` lands on the <input>; the error is read under the wire:model name.
     */
    $model = (string) $attributes->wire('model')->value();
    $id ??= 'hr-'.substr(md5($model.'|'.$label), 0, 10);
    $invalid = $model !== '' && $errors->has($model);
    $describedBy = collect([$hint !== null ? $id.'-hint' : null, $suffix !== null ? $id.'-suffix' : null, $id.'-error'])->filter()->implode(' ');
@endphp

<div @class([$attributes->get('class')])>
    <x-hr::field.label :for="$id" :required="$required">{{ $label }}</x-hr::field.label>
    <div @class(['hr-field-group' => $suffix !== null])>
        <input id="{{ $id }}" type="{{ $type }}" {{ $attributes->except('class')->class('hr-field') }} @if ($required) aria-required="true" @endif aria-invalid="{{ $invalid ? 'true' : 'false' }}" aria-describedby="{{ $describedBy }}" />
        @if ($suffix !== null)
            <span id="{{ $id }}-suffix" class="hr-affix" dir="ltr">{{ $suffix }}</span>
        @endif
    </div>
    @if ($hint !== null)
        <p id="{{ $id }}-hint" class="hr-hint">{{ $hint }}</p>
    @endif
    <x-hr::field.error :name="$model" :id="$id.'-error'" />
</div>
