{{--
    One question from config media-requests.fields, bound to answers.<key>. Choices update
    live (later questions depend on them); typed answers sync with the next request.
--}}
@php
    $key = $field['key'];
    $kind = $field['type'];
    $model = 'answers.'.$key;
    $options = $field['options'] ?? [];
    $required = ! empty($field['required']);
    $label = $catalog->fieldLabel($key);
    $hint = $catalog->hint($key);
    $placeholder = $catalog->placeholder($key);
    $wide = ! empty($field['full']) || (empty($field['half']) && in_array($kind, ['chips', 'checks', 'textarea', 'yesno'], true));
    $choices = collect($options)->map(fn (string $option): array => ['value' => $option, 'label' => $catalog->optionLabel($key, $option)])->all();
@endphp

<div @class(['@2xl/form:col-span-2' => $wide]) wire:key="field-{{ $key }}" data-field="{{ $key }}">
    @if (in_array($kind, ['chips', 'yesno'], true) && count($choices) <= 4)
        <x-ui.form-segmented wire:model.live="{{ $model }}" :label="$label" :options="$choices" :required="$required" :help="$hint" />
    @elseif (in_array($kind, ['chips', 'yesno', 'select'], true))
        <x-ui.form-select wire:model.live="{{ $model }}" :label="$label" :placeholder="__('common.select')" :required="$required" :help="$hint">
            @foreach ($choices as $choice)
                <option value="{{ $choice['value'] }}">{{ $choice['label'] }}</option>
            @endforeach
        </x-ui.form-select>
    @elseif ($kind === 'checks')
        <flux:checkbox.group wire:model.live="{{ $model }}" :label="$label . ($required ? ' *' : '')" :description="$hint" class="flex flex-wrap gap-x-4 gap-y-2">
            @foreach ($choices as $choice)
                <flux:checkbox :value="$choice['value']" :label="$choice['label']" wire:key="choice-{{ $key }}-{{ $choice['value'] }}" />
            @endforeach
        </flux:checkbox.group>
        @error($model)
            <p class="mt-1 text-xs text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    @elseif ($kind === 'check')
        <flux:checkbox wire:model.live="{{ $model }}" :label="$label . ($required ? ' *' : '')" :description="$hint" />
        @error($model)
            <p class="mt-1 text-xs text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    @elseif ($kind === 'textarea')
        <x-ui.form-textarea wire:model="{{ $model }}" :label="$label" :required="$required" :help="$hint" :placeholder="$placeholder" rows="3" maxlength="2000" />
    @else
        @php
            $inputType = ['number' => 'number', 'date' => 'date', 'time' => 'time'][$kind] ?? 'text';
            $isNumber = $kind === 'number';
        @endphp
        <x-ui.form-input wire:model="{{ $model }}" :label="$label" :type="$inputType" :required="$required" :help="$hint" :placeholder="$placeholder" :min="$isNumber ? 1 : null" :inputmode="$isNumber ? 'numeric' : null" />
    @endif
</div>
