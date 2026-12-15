@php
    /*
     * Someone who still has to turn on two-factor authentication only reaches
     * the security page: the inbox bell, its live channel and the badge
     * counts stay hidden until they have (see EnsureTwoFactorIsEnabled).
     */
    $showsInbox = auth()->check() && ! \App\Http\Middleware\EnsureTwoFactorIsEnabled::mustEnrol(auth()->user());
    /*
     * A page opened in a Desk tab (App\Support\Desk\DeskTab) renders without the frame: the Desk around
     * it already has the sidebar, top bar, Ask bar, tour and the one live notification channel.
     */
    $inTab = \App\Support\Desk\DeskTab::current();
    /* hc-hr's look (ui-hr.css) is scoped under this class. */
    $htmlClasses = trim(($inTab ? 'dk-in-tab ' : '').'ui-hr');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Enums\Locale::current()->direction() }}"@if ($htmlClasses !== '') class="{{ $htmlClasses }}"@endif>
    <head>
        @include('partials.head')
    </head>
    <body class="dk-body min-h-screen" @if ($showsInbox && ! $inTab) data-user-id="{{ auth()->id() }}" data-notification-popups="{{ auth()->user()->notification_popups ? 'on' : 'off' }}" data-session-lifetime="{{ (int) config('session.lifetime') }}" @endif @if ($inTab) data-desk-tab-page @endif data-request-failed="{{ __('errors.request_failed') }}" data-request-reference="{{ __('errors.reference', ['reference' => ':reference']) }}">
        {{-- First focusable element: shown only on keyboard focus; jumps past the side nav and top bar to the page's <main id="main">. --}}
        <a href="#main" class="skip-link" data-skip-link>{{ __('common.skip_to_content') }}</a>

        <div class="dk-app" data-app-shell>
            @auth
                @unless ($inTab)
                    <x-desk.side-nav :shows-inbox="$showsInbox" />
                @endunless
            @endauth

            <div class="dk-main" data-app-main>
                @unless ($inTab)
                    <x-desk.top-bar :shows-inbox="$showsInbox" />

                    {{-- "View as role" is on (App\Support\Access\ViewAsRole): say so on every page, with the way back. --}}
                    @auth
                        @php
                            $viewingAsRole = \App\Support\Access\ViewAsRole::viewing(auth()->user());
                        @endphp
                        @if ($viewingAsRole)
                            <div class="shrink-0 px-4 pt-3" data-test="view-as-banner">
                                <x-ui.alert tone="info">
                                    {{ __('access.view-as.banner', ['role' => \App\Support\Access\ViewAsRole::label($viewingAsRole)]) }}
                                    <x-slot:action>
                                        <form method="POST" action="{{ route('view-as-role.update') }}">
                                            @csrf
                                            <input type="hidden" name="role_id" value="" />
                                            <x-button type="submit" variant="quiet" size="sm" data-test="view-as-back">{{ __('access.view-as.back') }}</x-button>
                                        </form>
                                    </x-slot:action>
                                </x-ui.alert>
                            </div>
                        @endif
                    @endauth
                @endunless

                {{-- The page scrolls here, under the top bar, so its scrollbar never runs beside the bar. --}}
                <div class="dk-page-scroll" data-page-scroll>
                    {{ $slot }}
                </div>
            </div>
        </div>

        @if ($showsInbox && ! $inTab)
            <x-desk.phone-bar />
        @endif

        {{-- The Desk icon set as symbols, once per page: every x-desk.icon on the page points at it, so the page carries each drawing once. --}}
        <x-desk.icon-sprite />

        @if ($showsInbox && ! $inTab)
            {{-- The Ask bar's instant index, once per page. --}}
            <x-desk.ask-index />
            <livewire:desk.ask />
            @if (request()->routeIs('dashboard'))
                <livewire:desk.page-panels :route-name="request()->route()?->getName() ?? ''" :page-title="filled($title ?? null) ? __($title) : null" />
            @endif
        @endif

        @if ($showsInbox && ! $inTab && config('chat.enabled'))
            {{-- The chat dock (Modules\Hr\Livewire\Chat\Dock): persisted so open tabs survive wire:navigate. --}}
            @persist('chat-dock')
                <livewire:hr.chat.dock />
            @endpersist
            {{-- "Forward to…", outside the dock: the dock is hidden on the full chat page. --}}
            @persist('chat-forward')
                <livewire:hr.chat.forward />
            @endpersist
        @endif

        @if ($showsInbox && ! $inTab)
            {{-- The person card (Modules\Hr\Livewire\People\ProfileDrawer): any element with data-open-profile opens it. --}}
            @persist('profile-drawer')
                <livewire:hr.people.profile-drawer />
            @endpersist
        @endif

        @if ($showsInbox && ! $inTab)
            {{-- Page help (Modules\Hr\Support\HelpTopics), opened from the Help menu. --}}
            <x-hr::help.panel />

            {{-- Ready-made emails (hc-hr's announcement composer), opened from anywhere with the announcement-compose event. --}}
            @can('use', \Modules\Hr\Models\MessageTemplate::class)
                <livewire:hr::message-templates.announcements />
            @endcan

            {{-- The assistant's panel (hc-hr's widget), opened from the sidebar, persisted so an open panel survives wire:navigate. --}}
            @persist('assistant-widget')
                <x-hr::assistant.widget />
            @endpersist
        @endif

        @unless ($inTab)
            <x-tour.overlay />
        @endunless

        @if ($showsInbox && ! $inTab)
            {{-- hc-hr's keyboard shortcuts: "?" lists them, "g" then a letter opens a page (UI unification phase 3). --}}
            <x-ui.keyboard-shortcuts />
        @endif

        @persist('toast')
            <flux:toast.group position="bottom center">
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @auth
            {{-- In a Desk tab too: the tab's own page is the one being left. --}}
            <x-ui.unsaved-prompt />

            @unless ($inTab)
                @persist('notification-toasts')
                    <x-notifications.toasts />
                @endpersist

                <x-notifications.install-modal />

                @if ($showsInbox && ! request()->routeIs('notification-settings.edit'))
                    <x-notifications.install-banner />
                @endif
            @endunless
        @endauth

        @fluxScripts
    </body>
</html>
