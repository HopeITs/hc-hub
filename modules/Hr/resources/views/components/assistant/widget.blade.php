{{--
    The assistant's floating button and its small chat panel, on every page
    (hc-hr's assistant widget, ported 2026-12-12). The panel's Livewire
    component (hr.assistant.panel) is lazy: it mounts the first time the
    panel comes into view. It hides on the assistant page itself, where the
    conversation is already on screen. The button sits at the end corner,
    above the phone bar.
--}}
@if (app(\Modules\Hr\Support\Assistant\HrAssistant::class)->isAvailable() && (auth()->user()->employee_id !== null || auth()->user()->isAdministrator()))
    <div x-data="{
            open: false,
            onPage: false,
            check() { this.onPage = !! document.querySelector('[data-assistant-page]'); if (this.onPage) this.open = false; },
            show() { this.open = true; this.$nextTick(() => window.dispatchEvent(new CustomEvent('assistant-panel-opened'))); },
         }"
         x-init="check()"
         x-on:livewire:navigated.window="check()"
         x-on:keydown.escape.window="open = false"
         x-show="! onPage"
         class="fixed bottom-20 end-4 z-40 lg:bottom-6"
         data-assistant-widget>
        <div x-show="open" x-cloak x-transition
             class="absolute bottom-16 end-0 flex h-[28rem] max-h-[70dvh] w-[22rem] max-w-[calc(100vw-2rem)] flex-col overflow-hidden rounded-xl border border-secondary-soft bg-white shadow-xl dark:border-line dark:bg-surface-1"
             role="dialog" aria-label="{{ __('hr_communications.assistant.launcher') }}">
            <div class="flex items-center justify-between border-b border-secondary-soft px-4 py-2 dark:border-line">
                <h2 class="font-semibold">{{ __('hr_communications.assistant.launcher') }}</h2>
                <button type="button" x-on:click="open = false" aria-label="{{ __('hr_communications.assistant.close') }}" class="grid size-9 place-items-center rounded-full hover:bg-secondary-soft/50"><flux:icon.x-mark class="size-5" /></button>
            </div>
            {{-- Lazy: loads when it first comes into view, which is when the panel opens. --}}
            <div class="flex min-h-0 flex-1 flex-col">
                <livewire:hr.assistant.panel lazy />
            </div>
        </div>
        <button type="button" x-on:click="open ? open = false : show()" x-bind:aria-expanded="open.toString()"
                aria-label="{{ __('hr_communications.assistant.launcher') }}" title="{{ __('hr_communications.assistant.launcher') }}"
                class="grid size-14 place-items-center rounded-full bg-primary text-white shadow-lg hover:opacity-90" data-test="assistant-launcher">
            <flux:icon.sparkles class="size-6" />
        </button>
    </div>
@endif
