@props([
    /* Livewire properties the form is bound to, e.g. ['form', 'tiers']. Required: a save bar always guards its form. */
    'watch',
    /* Passed to the guard: the record being edited, when the page edits several in turn. */
    'key' => null,
])

@php
    /*
     * Sticky footer for a page form's save and cancel actions. It always renders
     * x-ui.unsaved-guard for the same properties, so a form cannot have the bar
     * without the leave question (resources/js/unsaved.js).
     */
@endphp

<div data-save-bar {{ $attributes->class(['sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-2 border-t border-secondary-soft bg-white/90 px-4 py-3 backdrop-blur sm:px-6 dark:border-line dark:bg-surface-1/90']) }}>
    <x-ui.unsaved-guard :watch="$watch" :key="$key" />

    {{ $slot }}
</div>
