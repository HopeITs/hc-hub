{{--
    "Ask HR" at the foot of the sidebar (user, 2026-12-15; it used to float in
    the page's end corner): an icon on the rail, icon and name when open. It
    opens the panel of x-hr::assistant.widget, which says back whether it is
    open. Not on the assistant page itself, where the conversation is already
    on screen. The row is as tall as the page footer; the classes are the sidebar's own link classes.
--}}
@props(['link' => ''])

@if (! request()->routeIs('hr.assistant') && app(\Modules\Hr\Support\Assistant\HrAssistant::class)->isAvailableTo(auth()->user()))
    <div class="nav-scroll flex h-[52px] shrink-0 items-center px-3" data-assistant-launcher>
        <button
            type="button"
            class="{{ $link }}"
            x-data="{ open: !! window.hcAssistantOpen }"
            x-on:assistant-state.window="open = $event.detail.open"
            x-on:click="window.hcSideNavClose?.(); $dispatch('assistant-toggle')"
            x-bind:aria-expanded="open.toString()"
            x-bind:class="open ? 'bg-hover text-ink' : 'text-ink-2 hover:bg-hover hover:text-ink'"
            aria-label="{{ __('hr_communications.assistant.launcher') }}"
            title="{{ __('hr_communications.assistant.launcher') }}"
            data-test="assistant-launcher"
        >
            <span class="flex size-5 shrink-0 items-center justify-center"><flux:icon.sparkles variant="outline" class="size-4" /></span>
            <span class="nav-fade ms-2 flex-1 whitespace-nowrap text-start text-body">{{ __('hr_communications.assistant.launcher') }}</span>
        </button>
    </div>
@endif
