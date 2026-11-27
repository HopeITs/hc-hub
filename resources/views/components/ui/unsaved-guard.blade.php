@props([
    /* Livewire property (or list of properties) the page form is bound to, e.g. "form" or ['form', 'tiers']. */
    'watch',
    /* The record the form edits, when one page edits several in turn (a selected user): a new key starts a new baseline. */
    'key' => null,
])

@php
    /*
     * Marks a page form as worth asking about: leaving the page while one of
     * these properties differs from what it held when the page opened asks
     * "Discard your changes?" first (resources/js/unsaved.js). It draws
     * nothing, so it can sit anywhere inside the page's Livewire component.
     * A save that stays on the page dispatches `unsaved-saved` from its action,
     * so the saved values become the new baseline.
     */
    $paths = array_values((array) $watch);
@endphp

<span hidden x-data="unsavedGuard(@js($paths))" x-on:unsaved-saved.window="rebase()" @if ($key !== null) wire:key="unsaved-guard-{{ $key }}" data-unsaved-key="{{ $key }}" @endif data-unsaved-guard data-unsaved-question="{{ __('common.discard_changes_question') }}"></span>
