@props([
    'label',
    'id' => null,
    'type' => 'text',
    'prefix' => null,
    'suffix' => null,
    'required' => false,
    'help' => null,
    'variant' => null,
    'compact' => false,
    'hideLabel' => false,
    'clearable' => false,
    'viewable' => false,
])

@php
    /*
     * A text, number, email, phone or date field in the header filter picker's
     * box. Every attribute that is not a prop (wire:model, maxlength, min, step,
     * placeholder, autofocus...) lands on the <input>; only `class` stays on the
     * wrapper, so callers can place the field in their grid. The error message
     * is read from the bag under the wire:model name.
     *
     * variant="search" adds a leading magnifier, type search and (with `clearable`)
     * a clear button; `compact` is the 38px desktop-toolbar height; `hideLabel`
     * keeps the label for screen readers only. x-ui.input forwards here.
     *
     * `viewable` on a password field adds a show/hide button that flips the
     * input between password and text.
     */
    $isSearch = $variant === 'search';
    $isViewable = $viewable && $type === 'password';
    $type = $isSearch ? 'search' : $type;
    $model = (string) $attributes->wire('model')->value();
    $id ??= $model !== '' ? 'field-'.substr(md5($model.'|'.$label), 0, 10) : 'field-'.\Illuminate\Support\Str::random(10);
    $error = $model !== '' ? $errors->first($model) : '';
    $describedBy = collect([
        $prefix !== null ? $id.'-prefix' : null,
        $suffix !== null ? $id.'-suffix' : null,
        $help !== null ? $id.'-help' : null,
        $error !== '' ? $id.'-error' : null,
    ])->filter()->implode(' ');
@endphp

<x-ui.form-field :label="$label" :for="$id" :hide-label="$hideLabel" :required="$required" :help="$help" :error="$error" :class="$attributes->get('class')">
    <div
        class="form-box"
        @if ($error !== '') data-invalid @endif
        @if ($compact) data-size="sm" @endif
        @if ($isViewable) x-data="{ shown: false }" @endif
        @if ($isSearch && $clearable) x-data="{ filled: false }" x-init="filled = $el.querySelector('input').value !== ''" x-on:input="filled = $event.target.value !== ''" @endif
    >
        @if ($isSearch)
            <flux:icon.magnifying-glass variant="micro" class="form-affix size-4" aria-hidden="true" />
        @endif

        @if ($prefix !== null)
            <span id="{{ $id }}-prefix" class="form-affix">{{ $prefix }}</span>
        @endif

        <input
            id="{{ $id }}"
            type="{{ $type }}"
            {{ $attributes->except('class')->class(['form-box-input', 'tabular-nums' => $type === 'number']) }}
            @if ($isViewable) x-bind:type="shown ? 'text' : 'password'" @endif
            @if ($required) required aria-required="true" @endif
            @if ($error !== '') aria-invalid="true" @endif
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
        />

        @if ($suffix !== null)
            <span id="{{ $id }}-suffix" class="form-affix">{{ $suffix }}</span>
        @endif

        @if ($isViewable)
            {{-- hc-hr's eye: crossed while the password is hidden, open once it shows. --}}
            <button
                type="button"
                class="-me-3 flex w-11 shrink-0 cursor-pointer items-center justify-center self-stretch text-ink-3 hover:text-ink-2"
                aria-label="{{ __('Toggle password visibility') }}"
                aria-controls="{{ $id }}"
                x-on:click="shown = ! shown"
                x-bind:aria-pressed="shown.toString()"
                data-test="toggle-password"
            >
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path x-show="! shown" d="M3 3l18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.4 5.5A9.5 9.5 0 0 1 12 5c5 0 8.5 4.5 9.5 7a13 13 0 0 1-2.8 3.9M6.2 6.9A13 13 0 0 0 2.5 12c1 2.5 4.5 7 9.5 7a9.6 9.6 0 0 0 4.4-1.1" />
                    <path x-show="shown" x-cloak d="M2.5 12c1-2.5 4.5-7 9.5-7s8.5 4.5 9.5 7c-1 2.5-4.5 7-9.5 7s-8.5-4.5-9.5-7zM15 12a3 3 0 1 1-6 0a3 3 0 0 1 6 0z" />
                </svg>
            </button>
        @endif

        @if ($isSearch && $clearable)
            <button
                type="button"
                class="form-clear"
                x-show="filled"
                x-cloak
                x-on:click="const field = $el.closest('.form-box').querySelector('input'); field.value = ''; field.dispatchEvent(new Event('input', { bubbles: true })); field.focus()"
                aria-label="{{ __('Clear input') }}"
            >
                <flux:icon.x-mark variant="micro" class="size-4" />
            </button>
        @endif
    </div>
</x-ui.form-field>
