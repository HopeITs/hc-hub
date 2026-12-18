@props(['showsInbox' => false])

@php
    $user = auth()->user();
    /* The employee's name follows the interface language, as the Desk greeting does. */
    $displayName = $user?->loadMissing('employee')->employee?->name ?? $user?->name;
    $current = \App\Enums\Locale::current();
    $other = $current === \App\Enums\Locale::Arabic ? \App\Enums\Locale::English : \App\Enums\Locale::Arabic;
    $otherName = $other === \App\Enums\Locale::Arabic ? 'العربية' : 'English';
    $guidelineUrl = 'https://docs.google.com/document/d/1-cQQQrmqRirFbkwU22RL9YkpIY1_D8n8/edit';
    $reportUrl = 'https://forms.gle/5QfGGarkeejAe3HS6';
    /* "View as role": offered only to someone who really holds two roles or more. */
    $viewAsRoles = $user instanceof \Modules\Core\Models\User ? \App\Support\Access\ViewAsRole::options($user) : collect();
    $viewingAs = \App\Support\Access\ViewAsRole::viewing($user);
@endphp

{{--
    The top bar, as hc-hr's header: the menu button and logo mark (narrow screens only),
    the Ask bar in the middle of the screen, then the other language, hc-hr's icon island
    (Help menu, tour, chat, announcements, bell) and the avatar menu, which also switches light and
    dark. Below 560px the language moves into the avatar menu and the tour into the Help menu. The bar gains a shadow once the page scrolls (top-bar.js).
--}}
<header class="dk-top dk-scope" data-desk-top-bar data-top-bar-actions>
    <div class="dk-top-in" id="top">
        <div class="dk-top-start">
            <button type="button" class="dk-iconbtn dk-top-menu" x-data x-on:click="window.hcSideNavOpenMobile?.()" aria-label="{{ __('navigation.open_menu') }}" data-side-nav-open>
                <flux:icon.bars-3 variant="outline" class="size-5" />
            </button>

            <a class="dk-top-mark" href="{{ route('dashboard') }}" wire:navigate aria-label="{{ __('desk.logo_label') }}">
                <img src="{{ asset('logo-hub-icon.svg') }}" alt="" data-no-dim />
            </a>

        </div>

        <div class="dk-top-find">
            <button type="button" class="dk-ask" x-data x-on:click="$dispatch('dk-ask-open')" aria-label="{{ __('desk.ask_placeholder') }}" aria-keyshortcuts="Control+K Meta+K /" data-desk-ask>
                <span class="dk-inner">
                    <flux:icon.magnifying-glass variant="outline" class="size-5" />
                    <span class="dk-ph">{{ __('desk.ask_placeholder') }}</span>
                    <kbd class="dk-ask-kbd" aria-hidden="true">{{ __('desk.key_search') }}</kbd>
                </span>
            </button>
        </div>

        <div class="dk-top-end">
            {{-- The other language as text, before the icon island, as in hc-hr's header. --}}
            <form method="POST" action="{{ route('locale.update') }}" class="dk-top-lang" data-locale-toggle>
                @csrf
                <button type="submit" name="locale" value="{{ $other->value }}" class="dk-iconbtn dk-tip" aria-label="{{ __('desk.switch_language_to', ['language' => $otherName]) }}" data-tip="{{ $otherName }}">
                    {{ $other === \App\Enums\Locale::Arabic ? 'AR' : 'EN' }}
                </button>
            </form>

            <div class="dk-tools" role="group" aria-label="{{ __('navigation.tools') }}" data-desk-tools>
                <div class="dk-pmenu dk-helpmenu" x-data="hcTopMenu" x-on:click.outside="close()" x-on:keydown.escape.stop="close(true)" data-tour="help" data-help-menu>
                    <button type="button" class="dk-iconbtn dk-tip" x-ref="trigger" x-on:click="toggle()" x-on:keydown.arrow-down.prevent="show(true)" x-bind:aria-expanded="open.toString()" aria-haspopup="menu" aria-label="{{ __('navigation.help') }}" data-tip="{{ __('navigation.help') }}" data-help-trigger>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>
                        <span class="dk-fresh dk-phone-only" x-data="hcTourTrigger" x-show="fresh" x-on:hc-tour-seen.window="fresh = false" x-cloak aria-hidden="true"></span>
                    </button>
                    <div class="dk-pop dk-menu dk-helpmenu-pop" role="menu" aria-label="{{ __('navigation.help') }}" x-ref="menu" x-show="open" x-cloak x-on:keydown="navigate($event)" x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from" x-transition:leave="dk-menu-out" x-transition:leave-end="dk-menu-from">
                        <p class="dk-pop-h">{{ __('navigation.help') }}</p>
                        <button type="button" role="menuitem" class="dk-phone-only" x-on:click="startTour()" data-test="tour-start-menu-item">
                            <flux:icon.sparkles variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('tour.start') }}</strong><small>{{ __('navigation.help_tour_hint') }}</small></span>
                        </button>
                        <a role="menuitem" href="{{ $guidelineUrl }}" target="_blank" rel="noopener noreferrer" x-on:click="close()" data-guideline>
                            <flux:icon.book-open variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('navigation.guideline') }}</strong><small>{{ __('navigation.help_guideline_hint') }}</small></span>
                            <flux:icon.arrow-up-right variant="micro" class="dk-menu-ext dk-flip" />
                        </a>
                        <button type="button" role="menuitem" x-on:click="close(); window.dispatchEvent(new CustomEvent('help-open'))" data-help-open>
                            <flux:icon.question-mark-circle variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('help.panel.open') }}</strong><small>{{ __('navigation.help_page_hint') }}</small></span>
                        </button>
                        <a role="menuitem" href="{{ route('hr.feedback.index') }}" wire:navigate x-on:click="close()" data-send-feedback>
                            <flux:icon.chat-bubble-bottom-center-text variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('navigation.send_feedback') }}</strong><small>{{ __('navigation.help_feedback_hint') }}</small></span>
                        </a>
                        <a role="menuitem" href="{{ $reportUrl }}" target="_blank" rel="noopener noreferrer" x-on:click="close()" data-report-bug>
                            <flux:icon.bug-ant variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('navigation.report_a_problem') }}</strong><small>{{ __('navigation.help_report_hint') }}</small></span>
                            <flux:icon.arrow-up-right variant="micro" class="dk-menu-ext dk-flip" />
                        </a>
                        <span x-data="{ state: window.hcApp?.state() ?? 'unavailable' }" x-on:hc-app-install-change.window="state = $event.detail" x-show="state !== 'installed'" x-cloak class="contents" data-install-menu-item>
                            <button type="button" role="menuitem" x-show="state === 'available'" x-on:click="close(); $flux.modal('install-app').show()" aria-haspopup="dialog" data-test="top-bar-install-app">
                                <flux:icon.arrow-down-tray variant="outline" class="dk-menu-ic" />
                                <span class="dk-menu-t"><strong>{{ __('desk.install_app') }}</strong><small>{{ __('navigation.help_install_hint') }}</small></span>
                            </button>
                            <a role="menuitem" x-show="state !== 'available'" href="{{ route('notification-settings.edit') }}#desktop-app" wire:navigate x-on:click="close()" data-test="top-bar-install-steps">
                                <flux:icon.arrow-down-tray variant="outline" class="dk-menu-ic" />
                                <span class="dk-menu-t"><strong>{{ __('desk.install_app') }}</strong><small>{{ __('navigation.help_install_hint') }}</small></span>
                            </a>
                        </span>
                    </div>
                </div>

                {{-- The guided tour, with a dot until it has been taken. On a phone it is a row of the Help menu. --}}
                <button type="button" class="dk-iconbtn dk-tip dk-tour-btn" x-data="hcTourTrigger" x-on:click="begin()" x-on:hc-tour-seen.window="fresh = false" aria-haspopup="dialog" aria-label="{{ __('tour.start') }}" data-tip="{{ __('tour.start') }}" data-tour="tour" data-test="tour-start-button">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m16.24 7.76-2.12 6.36-6.36 2.12 2.12-6.36 6.36-2.12z"/></svg>
                    <span class="dk-fresh" x-show="fresh" x-cloak aria-hidden="true"></span>
                </button>

                @if ($showsInbox && config('chat.enabled'))
                    <livewire:hr.chat.header-button />
                @endif

                @if ($showsInbox && $user?->can('use', \Modules\Hr\Models\MessageTemplate::class))
                    {{-- Ready-made emails from any page (hc-hr's header envelope). --}}
                    <button type="button" class="dk-iconbtn dk-tip" x-on:click="Livewire.dispatch('announcement-compose')" aria-label="{{ __('hr_messages.announcements.title') }}" data-tip="{{ __('hr_messages.announcements.title') }}" data-announcement-open>
                        <flux:icon.envelope variant="outline" class="size-5" />
                    </button>
                @endif

                @if ($showsInbox)
                    <livewire:notifications.bell />
                @endif
            </div>

            @auth
                <div class="dk-pmenu dk-usermenu" x-data="hcTopMenu" x-on:click.outside="close()" x-on:keydown.escape.stop="close(true)" data-tour="profile" data-user-menu>
                    <button type="button" class="dk-me" x-ref="trigger" x-on:click="toggle()" x-on:keydown.arrow-down.prevent="show(true)" x-bind:aria-expanded="open.toString()" aria-haspopup="menu" aria-label="{{ __('desk.account_menu') }}" data-user-menu-trigger>
                        <x-ui.avatar :src="$user?->avatarUrl()" class="dk-avatar" />
                        {{-- Whoever reads this page is in the hub right now, so their own dot needs no query. --}}
                        @if ($user?->employee_id !== null)
                            <x-hr::employees.presence :status="['tone' => \Modules\Hr\Support\Employees\WorkPresence::Online, 'label' => __('hr_presence.online')]" on-avatar />
                        @endif
                    </button>
                    <div class="dk-pop dk-menu dk-usermenu-pop" role="menu" aria-label="{{ __('desk.account_menu') }}" x-ref="menu" x-show="open" x-cloak x-on:keydown="navigate($event)" x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from" x-transition:leave="dk-menu-out" x-transition:leave-end="dk-menu-from">
                        <div class="dk-usermenu-who">
                            <x-ui.avatar :src="$user?->avatarUrl()" class="dk-avatar dk-avatar-lg" />
                            <span class="min-w-0">
                                <strong>{{ $displayName }}</strong>
                                @if ($primaryRole = $user->primaryRole())
                                    <small data-user-role dir="auto">{{ $primaryRole->label() }}</small>
                                @endif
                                <small>{{ $user->email }}</small>
                            </span>
                        </div>
                        <a role="menuitem" href="{{ route('security.edit') }}" wire:navigate x-on:click="close()" data-test="security-menu-item">
                            <flux:icon.lock-closed variant="outline" class="dk-menu-ic" />
                            <span class="dk-menu-t"><strong>{{ __('common.security') }}</strong></span>
                        </a>
                        {{-- The page is closed to someone who still has to turn on two-factor, like the bell. --}}
                        @if ($showsInbox)
                            <a role="menuitem" href="{{ route('notification-settings.edit') }}" wire:navigate x-on:click="close()" data-test="notification-settings-menu-item">
                                <flux:icon.bell variant="outline" class="dk-menu-ic" />
                                <span class="dk-menu-t"><strong>{{ __('desk.my_notifications') }}</strong></span>
                            </a>
                        @endif
                        {{-- Light or dark: not in the bar, as in hc-hr's header. --}}
                        <button type="button" role="menuitem" data-theme-toggle x-on:click="hcToggleAppearance()">
                            <flux:icon.sun variant="outline" class="dk-menu-ic" x-show="! $flux.dark" x-cloak />
                            <flux:icon.moon variant="outline" class="dk-menu-ic" x-show="$flux.dark" x-cloak />
                            <span class="dk-menu-t"><strong>{{ __('common.appearance') }}</strong></span>
                        </button>
                        {{-- "View as role": see the hub as one of your own roles, or as all of them. --}}
                        @if ($viewAsRoles->count() >= 2)
                            <div class="contents" role="group" aria-label="{{ __('access.view-as.label') }}" data-test="view-as-menu">
                                <p class="dk-pop-h">{{ __('access.view-as.label') }}</p>
                                <form method="POST" action="{{ route('view-as-role.update') }}" class="contents">
                                    @csrf
                                    <button type="submit" role="menuitemradio" aria-checked="{{ $viewingAs === null ? 'true' : 'false' }}" name="role_id" value="" data-test="view-as-all">
                                        <flux:icon.user-group variant="outline" class="dk-menu-ic" />
                                        <span class="dk-menu-t"><strong>{{ __('access.view-as.all') }}</strong></span>
                                        @if ($viewingAs === null)
                                            <flux:icon.check variant="micro" class="dk-menu-ext" />
                                        @endif
                                    </button>
                                </form>
                                @foreach ($viewAsRoles as $viewAsRole)
                                    <form method="POST" action="{{ route('view-as-role.update') }}" class="contents">
                                        @csrf
                                        <button type="submit" role="menuitemradio" aria-checked="{{ $viewingAs?->is($viewAsRole) ? 'true' : 'false' }}" name="role_id" value="{{ $viewAsRole->id }}" data-test="view-as-role-{{ $viewAsRole->id }}">
                                            <flux:icon.user variant="outline" class="dk-menu-ic" />
                                            <span class="dk-menu-t"><strong>{{ \App\Support\Access\ViewAsRole::label($viewAsRole) }}</strong></span>
                                            @if ($viewingAs?->is($viewAsRole))
                                                <flux:icon.check variant="micro" class="dk-menu-ext" />
                                            @endif
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        @endif
                        {{-- Below 560px the language leaves the bar and sits here. --}}
                        <div class="dk-narrow-tools">
                            <form method="POST" action="{{ route('locale.update') }}" class="contents" data-locale-form>
                                @csrf
                                <button type="submit" role="menuitem" name="locale" value="{{ $other->value }}" lang="{{ $other->value }}">
                                    <flux:icon.language variant="outline" class="dk-menu-ic" />
                                    <span class="dk-menu-t"><strong>{{ $otherName }}</strong></span>
                                </button>
                            </form>
                        </div>
                        <form method="POST" action="{{ route('logout') }}" class="dk-usermenu-out">
                            @csrf
                            <button type="submit" role="menuitem" class="dk-danger" data-test="logout-button">
                                <flux:icon.arrow-right-start-on-rectangle variant="outline" class="dk-menu-ic dk-flip" />
                                <span class="dk-menu-t"><strong>{{ __('common.log_out') }}</strong></span>
                            </button>
                        </form>
                    </div>
                </div>
            @endauth
        </div>
    </div>
</header>
