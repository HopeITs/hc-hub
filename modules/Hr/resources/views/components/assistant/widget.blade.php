{{--
    The assistant's small chat panel, on every page (hc-hr's assistant
    widget, ported 2026-12-12). The sidebar's "Ask HR" button opens it
    (x-hr::assistant.launcher), so it sits beside the sidebar, above the chat
    bar; on a phone it spans the screen above the phone bar. The panel's
    Livewire component (hr.assistant.panel) is lazy: it mounts the first time
    the panel comes into view. It closes on the assistant page itself, where
    the conversation is already on screen, and when the chat dock is used,
    which opens in the same corner.
--}}
@if (app(\Modules\Hr\Support\Assistant\HrAssistant::class)->isAvailableTo(auth()->user()))
    <div x-data="{
            open: false,
            check() { if (document.querySelector('[data-assistant-page]')) this.open = false; },
            show() { this.open = true; this.$nextTick(() => window.dispatchEvent(new CustomEvent('assistant-panel-opened'))); },
         }"
         x-init="check(); $watch('open', (value) => { window.hcAssistantOpen = value; $dispatch('assistant-state', { open: value }); })"
         x-on:assistant-toggle.window="open ? open = false : show()"
         x-on:click.window="if ($event.target instanceof Element && $event.target.closest('[data-testid=chat-dock]')) open = false"
         x-on:livewire:navigated.window="check()"
         x-on:keydown.escape.window="open = false"
         data-assistant-widget>
        <div x-show="open" x-cloak x-transition
             class="fixed bottom-20 start-4 z-[9600] flex h-[28rem] max-h-[70dvh] w-[22rem] max-w-[calc(100vw-2rem)] flex-col min-[900px]:bottom-[calc(var(--chat-dock-lift,0px)+3.25rem)] min-[900px]:start-[calc(var(--side-w)+1rem)] overflow-hidden rounded-xl border border-secondary-soft bg-white shadow-xl dark:border-line dark:bg-surface-1"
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
    </div>
@endif
