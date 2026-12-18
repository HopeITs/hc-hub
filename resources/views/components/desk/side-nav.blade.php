@props(['showsInbox' => false])

@php
    $user = auth()->user();
    $destinations = app(\App\Support\Desk\Destinations::class);
    $routeName = request()->route()?->getName() ?? '';
    $groups = $destinations->sidebarFor($user);
    $moduleCounts = $showsInbox ? app(\App\Notifications\UnreadCounts::class)->for($user)['modules'] : [];
    $currentLink = $destinations->currentFor($user, $routeName)['route'] ?? null;
    $isCurrent = fn (string $route): bool => $route === $currentLink;
    /* A link's badge counts its module, or its family: the Report Tracker also counts the monthly and donor report pages it fronts. */
    $modulesOf = fn (array $item): array => \App\Support\Desk\Destinations::badgeModulesOf($item['module']);
    $countOf = fn (array $item): int => array_sum(array_map(fn (string $module): int => (int) ($moduleCounts[$module] ?? 0), $modulesOf($item)));
    /* The Dashboard's number is what waits on the person (hc-hr's work inbox count); it belongs to no module. The last one known: side-nav.js asks for a new one when it is due. */
    $knownWaiting = $showsInbox ? app(\App\Support\WorkItems\WaitingCount::class)->known($user) : ['count' => 0, 'due' => false];
    $waiting = $knownWaiting['count'];
    $badge = fn (int $count): string => $count > 99 ? '99+' : (string) $count;
    $dueModules = app(\App\Support\Desk\NavDeadlines::class)->modulesFor($user);
    /* On My desk every page can be dragged onto the Desk, or added with its "+" (resources/js/desk-drop.js). */
    $onDesk = $routeName === 'dashboard';

    /* Every page the sidebar offers, by route, for the Pinned zone. */
    $pages = collect($groups)->flatMap(fn (array $group): array => $group['items'])->keyBy('route');
    $pinnable = $pages->map(fn (array $item): array => [
        'label' => $item['label'],
        'href' => route($item['route']),
        'count' => $countOf($item),
        'module' => implode(',', $modulesOf($item)),
    ])->all();
    $pins = collect($user->nav_pins ?? [])->filter(fn (mixed $pin): bool => is_string($pin) && $pages->has($pin))->values()->all();

    /* Inside a project, the sidebar leads with that row's own sections. Y-16
       (D-93): projects.show carries a slug, not a bound model, because an old
       project slug must redirect to its row (D-94) rather than 404. */
    $project = $routeName === 'projects.show' ? request()->route('project') : null;
    $project = is_string($project)
        ? app(\Modules\Tracking\Support\Locations\LocationFromSlug::class)->row($project)
        : null;
    $sections = [];

    if ($project !== null) {
        $tab = (string) request()->query('tab', '');
        $sections = collect([
            ['tab' => '', 'label' => __('navigation.section_story'), 'icon' => 'nav-book-open'],
            ['tab' => 'tasks', 'label' => __('navigation.section_tasks'), 'icon' => 'nav-square-check-big'],
            ['tab' => 'risks', 'label' => __('navigation.section_risks'), 'icon' => 'nav-siren'],
            ['tab' => 'targets', 'label' => __('navigation.section_targets'), 'icon' => 'nav-crosshair'],
            ['tab' => 'proposals', 'label' => __('navigation.section_funding'), 'icon' => 'nav-wallet'],
            ['tab' => 'files', 'label' => __('navigation.section_files'), 'icon' => 'nav-paperclip'],
        ])->map(fn (array $section): array => $section + [
            'href' => route('projects.show', $section['tab'] === '' ? [$project] : [$project, 'tab' => $section['tab']]),
            'current' => $section['tab'] === $tab || ($section['tab'] === '' && $tab === ''),
        ])->all();
    }

    /*
     * hc-hr's areas (its App\Support\Navigation): the person's own pages first under "My space",
     * which the icon rail keeps; every other area folds away in the rail and opens from its heading.
     * The Desk's groups map onto them in hc-hr's order.
     */
    $areaOf = [
        'overview' => 'my-space',
        'workspace' => 'my-space',
        'people' => 'people',
        'recruitment' => 'recruitment',
        'strategy_planning' => 'strategy_planning',
        'projects_delivery' => 'projects_delivery',
        'monitoring_evaluation' => 'monitoring_evaluation',
        'funding_finance' => 'funding_finance',
        'administration' => 'administration',
        'you' => 'you',
    ];
    $areaLabels = [
        'my-space' => __('navigation.area_my_space'),
        'people' => __('navigation.area_hr'),
        'administration' => __('navigation.area_settings'),
    ];
    $areas = [];

    /* Pages that are not the person's own leave My space, as in hc-hr: media requests get their own area,
       news joins the organisation's pages, feedback the settings; the HR assistant opens from its button at the sidebar's foot. */
    $areaOfRoute = fn (string $route, string $area): ?string => match (true) {
        $route === 'hr.assistant' => null,
        str_starts_with($route, 'media-requests.') => 'media',
        $route === 'hr.news.index' => 'organisation',
        $route === 'hr.feedback.index' => 'administration',
        default => $area,
    };
    $areaLabels['media'] = __('navigation.area_media');
    $areaLabels['organisation'] = __('navigation.area_organisation');
    $order = ['my-space', 'people', 'recruitment', 'strategy_planning', 'projects_delivery', 'monitoring_evaluation', 'funding_finance', 'media', 'administration', 'organisation', 'you'];

    foreach ($groups as $group) {
        foreach ($group['items'] as $item) {
            $areaId = $areaOfRoute($item['route'], $areaOf[$group['group']] ?? $group['group']);

            if ($areaId === null) {
                continue;
            }

            $areas[$areaId] ??= ['id' => $areaId, 'label' => $areaLabels[$areaId] ?? $group['label'], 'items' => []];
            $areas[$areaId]['items'][] = $item;
        }
    }

    $areas = collect($areas)->sortBy(fn (array $area): int => array_search($area['id'], $order, true) === false ? 99 : array_search($area['id'], $order, true))->values()->all();
    /* Settings leaves the list for a button of its own at the foot, above "Ask HR" (user, 2026-12-15). */
    $settings = collect($areas)->firstWhere('id', 'administration');
    $areas = array_values(array_filter($areas, fn (array $area): bool => $area['id'] !== 'administration'));
    $link = 'nav-press nav-link group relative flex w-full min-h-11 items-center rounded-full px-3 py-2 font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus min-[900px]:min-h-9 min-[900px]:py-1';
    $linkOn = 'bg-hover font-semibold text-ink';
    $linkOff = 'text-ink-2 hover:bg-hover hover:text-ink';
    $heading = 'flex w-full min-h-11 items-center justify-between gap-2 whitespace-nowrap rounded-control px-3 text-caption font-semibold uppercase tracking-wider text-ink-3 min-[900px]:min-h-8';
    $starIcon = '<svg class="size-4" aria-hidden="true"><use href="#nav-star"></use></svg>';
@endphp

{{--
    The application sidebar, drawn as hc-hr draws it (hc-hr livewire/layout/sidebar.blade.php): a frosted
    column with the logo row, the role it acts as, then the areas. "My space" (the person's own pages) comes
    first and is the one the 80px icon rail keeps; every other area folds away in the rail and opens from its
    heading. Opening and closing animate on hc-hr's clock (resources/css/sidebar.css). The pages are the
    viewer's own (App\Support\Desk\Destinations); pinned pages lead, and inside a project its sections do.
    Below 900px the top bar's menu button lays the open sidebar over the page.
--}}
<nav
    @class(['dk-side dk-scope sidebar-material border-e border-line-soft shadow-e3', 'dk-side-ondesk' => $onDesk])
    aria-label="{{ __('navigation.application_navigation') }}"
    x-data="hcSideNav({ pins: @js($pins), pages: @js($pinnable), pinUrl: @js(route('nav.pins.toggle')), context: @js($project !== null), waitingUrl: @js($knownWaiting['due'] ? route('nav.waiting') : null), pinLabel: @js(__('navigation.pin_page', ['page' => ':page'])), unpinLabel: @js(__('navigation.unpin_page', ['page' => ':page'])) })"
    x-effect="drawStars()"
    x-on:click="pinFrom($event)"
    x-on:notification-counts.window="syncCounts($event.detail?.counts?.modules ?? {})"
    data-side-nav
>
    {{-- The star every row points at, drawn once. --}}
    <svg class="hidden" aria-hidden="true"><symbol id="nav-star" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7"><path stroke-linejoin="round" d="m12 3.5 2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9L12 3.5Z"/></symbol></svg>

    {{-- The logo row is as tall as the top bar, so the two dividers form one line. The full logo and the mark cross-fade in place. --}}
    <a class="relative flex h-[73px] shrink-0 items-center overflow-hidden border-b border-line-soft ps-6" href="{{ route('dashboard') }}" wire:navigate aria-label="{{ __('desk.logo_label') }}" data-desk-logo>
        <span class="nav-fade block w-[8.25rem]">
            <img class="dk-side-word dk-side-word-light h-auto w-full" src="{{ asset('logo-hub.png') }}" alt="{{ config('app.name') }}" data-no-dim />
            <img class="dk-side-word dk-side-word-dark h-auto w-full" src="{{ asset('logo-hub-white.png') }}" alt="{{ config('app.name') }}" data-no-dim />
        </span>
        <img class="nav-fade-in absolute start-6 top-1/2 size-8 -translate-y-1/2 object-contain" src="{{ asset('logo-hub-icon.svg') }}" alt="" aria-hidden="true" data-no-dim />
    </a>

    <button
        type="button"
        class="nav-press absolute top-[57px] z-50 hidden size-8 items-center justify-center rounded-full border border-line-soft bg-card text-ink-2 shadow-e2 hover:border-line hover:bg-hover hover:text-ink min-[900px]:flex ltr:-right-4 rtl:-left-4"
        x-on:click="toggle()"
        x-bind:aria-expanded="expanded.toString()"
        x-bind:aria-label="expanded ? @js(__('navigation.collapse_sidebar')) : @js(__('navigation.expand_sidebar'))"
        x-bind:title="expanded ? @js(__('navigation.collapse_sidebar')) : @js(__('navigation.expand_sidebar'))"
        data-side-toggle
    >
        <svg class="nav-arrow size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" />
        </svg>
    </button>

    {{-- Which role the menu belongs to: hc-hr's "Working as" line under the logo. --}}
    @if ($sideRole = $user->primaryRole())
        <div class="nav-fold">
            <p class="whitespace-nowrap px-6 pt-3 text-caption text-ink-2" data-side-role>{{ __('navigation.acting_as') }}: <strong class="font-semibold text-ink" dir="auto">{{ $sideRole->label() }}</strong></p>
        </div>
    @endif

    <div class="sidebar-scroll nav-scroll min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-3 pb-4 pt-3" x-ref="scroll" x-on:scroll.passive="remember()">
        {{-- Inside a project: its own sections first; "All pages" swaps back to the full sidebar. --}}
        @if ($project !== null)
            <section class="mb-3" x-show="context" data-side-context="{{ $project->getRouteKey() }}">
                <button type="button" class="{{ $link }} {{ $linkOff }}" x-on:click="context = false" title="{{ __('navigation.all_pages') }}" data-side-context-back>
                    <span class="flex size-5 shrink-0 items-center justify-center"><flux:icon.arrow-left variant="micro" class="size-4 rtl:-scale-x-100" /></span>
                    <span class="nav-fade ms-2 flex-1 whitespace-nowrap text-start text-body">{{ __('navigation.all_pages') }}</span>
                </button>
                <div class="nav-fold"><p class="truncate px-3 pb-1 pt-2 text-caption font-semibold uppercase tracking-wider text-ink-3" dir="auto" title="{{ $project->headline() }}">{{ $project->headline() }}</p></div>
                <ul class="space-y-1">
                    @foreach ($sections as $section)
                        <li>
                            <a href="{{ $section['href'] }}" wire:navigate @class([$link, $section['current'] ? $linkOn : $linkOff]) @if ($section['current']) aria-current="page" @endif title="{{ $section['label'] }}" data-side-section="{{ $section['tab'] }}">
                                <span class="flex size-5 shrink-0 items-center justify-center"><flux:icon :name="$section['icon']" variant="outline" class="size-4" /></span>
                                <span class="nav-fade ms-2 flex-1 whitespace-nowrap text-start text-body">{{ $section['label'] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <ul class="space-y-1 font-medium" @if ($project !== null) x-show="! context" x-cloak @endif>
            {{-- Pinned pages first, as hc-hr's favourites: shown only once something is pinned. --}}
            <li class="nav-fold" data-side-personal x-show="pins.length > 0" @style(['display: none' => $pins === []])>
                <div>
                    <p class="whitespace-nowrap px-3 py-[3px] pt-2 text-caption font-semibold uppercase tracking-wider text-ink-3">{{ __('navigation.pinned') }}</p>
                    <ul class="space-y-1" x-init="$el.querySelectorAll('[data-side-pin-drawn]').forEach((row) => row.remove())" data-side-pins>
                        <template x-for="route in pins" :key="route">
                            <li class="group/item relative">
                                <a x-bind:href="pages[route]?.href" wire:navigate class="{{ $link }} {{ $linkOff }} pe-10" x-bind:title="pages[route]?.label" x-bind:data-side-pinned="route" x-bind:data-desk-route="route">
                                    <span class="nav-fade ms-2 flex-1 truncate whitespace-nowrap text-start text-body" x-text="pages[route]?.label"></span>
                                    <span class="nav-badge side-count" x-show="pages[route]?.count > 0" x-text="pages[route]?.count > 99 ? '99+' : pages[route]?.count"></span>
                                </a>
                                <button type="button" class="nav-star absolute end-0 top-1/2 z-10 grid size-9 -translate-y-1/2 place-items-center rounded-control text-ink" aria-pressed="true" x-on:click.prevent.stop="pin(route)" x-bind:aria-label="@js(__('navigation.unpin_page', ['page' => ':page'])).replace(':page', pages[route]?.label ?? '')">{!! $starIcon !!}</button>
                            </li>
                        </template>
                        {{-- The same rows as the page opens, until Alpine draws its own in the same frame: without them the list below jumps down. --}}
                        @foreach ($pins as $pin)
                            <li class="group/item relative" data-side-pin-drawn>
                                <a href="{{ $pinnable[$pin]['href'] }}" class="{{ $link }} {{ $linkOff }} pe-10">
                                    <span class="nav-fade ms-2 flex-1 truncate whitespace-nowrap text-start text-body">{{ $pinnable[$pin]['label'] }}</span>
                                    @if ($pinnable[$pin]['count'] > 0)
                                        <span class="nav-badge side-count">{{ $badge($pinnable[$pin]['count']) }}</span>
                                    @endif
                                </a>
                                <span class="nav-star absolute end-0 top-1/2 z-10 grid size-9 -translate-y-1/2 place-items-center text-ink" aria-pressed="true" aria-hidden="true">{!! $starIcon !!}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </li>

            @foreach ($areas as $area)
                @php
                    $areaId = $area['id'];
                    $isMine = $areaId === 'my-space';
                    $holdsCurrent = collect($area['items'])->contains(fn (array $item): bool => $isCurrent($item['route']));
                    $areaCount = collect($area['items'])->sum($countOf);
                    $isDue = collect($area['items'])->contains(fn (array $item): bool => array_intersect($modulesOf($item), $dueModules) !== []);
                @endphp
                {{-- Areas the rail leaves out fold away rather than vanish, so My space glides up. --}}
                <li @class(['w-full', 'nav-fold' => ! $isMine]) data-side-group="{{ $areaId }}" data-nav-area="{{ $areaId }}"
                    @unless ($isMine || $holdsCurrent) x-data="{ open: $store.hcNav.isOpen(@js($areaId)) }" @endunless>
                    <div>
                        <div class="nav-fold"><div class="pt-2">
                            @if ($isMine || $holdsCurrent)
                                <span class="block whitespace-nowrap px-3 py-[3px] text-caption font-semibold uppercase tracking-wider text-ink-3" data-side-area-heading="{{ $areaId }}" @if ($isDue) title="{{ __('navigation.due_soon') }}" data-side-due @endif>{{ $area['label'] }}</span>
                            @else
                                <button
                                    type="button"
                                    class="{{ $heading }} hover:bg-hover hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                                    x-on:click="open = ! open; $store.hcNav.remember(@js($areaId), open)"
                                    x-bind:aria-expanded="open.toString()"
                                    aria-controls="nav-area-{{ $areaId }}"
                                    data-side-group-toggle="{{ $areaId }}"
                                    data-side-group-modules="{{ collect($area['items'])->flatMap($modulesOf)->unique()->implode(',') }}"
                                    @if ($isDue) title="{{ __('navigation.due_soon') }}" data-side-due @endif
                                >
                                    <span class="flex items-center">
                                        {{ $area['label'] }}
                                        @if ($areaCount > 0)
                                            <span class="side-count" data-side-badge>{{ $badge($areaCount) }}</span>
                                        @endif
                                    </span>
                                    <svg class="nav-chevron size-3 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19 9-7 7-7-7" /></svg>
                                </button>
                            @endif
                        </div></div>

                        <ul id="nav-area-{{ $areaId }}" class="space-y-1" @unless ($isMine || $holdsCurrent) x-show="open" x-cloak @endunless>
                            @foreach ($area['items'] as $item)
                                @include('partials.side-nav-item')
                            @endforeach
                        </ul>
                    </div>
                </li>
            @endforeach
        </ul>
    </div>

    {{-- At the foot of the column, also on the rail: Settings, whose pages open in a menu beside the sidebar, then "Ask HR".
         Settings is as tall as the chat dock's bar and stands on the same line, so the two read as one row. --}}
    @if ($settings !== null)
        @php
            $isMine = false;
            $settingsCount = collect($settings['items'])->sum($countOf);
            $settingsCurrent = collect($settings['items'])->contains(fn (array $item): bool => $isCurrent($item['route']));
        @endphp
        <div
            class="nav-scroll relative flex h-10 shrink-0 items-center px-3"
            x-data="{ open: false }"
            x-on:click.outside="open = false"
            x-on:keydown.escape="if (open) { open = false; $refs.settings.focus() }"
            data-side-settings
        >
            <button
                type="button"
                x-ref="settings"
                class="{{ $link }}"
                x-on:click="open = ! open"
                x-bind:aria-expanded="open.toString()"
                x-bind:class="open || @js($settingsCurrent) ? 'bg-hover text-ink' : 'text-ink-2 hover:bg-hover hover:text-ink'"
                aria-controls="side-settings-menu"
                title="{{ $settings['label'] }}"
                data-side-settings-toggle
                data-side-module="{{ collect($settings['items'])->flatMap($modulesOf)->unique()->implode(',') }}"
            >
                <span class="flex size-5 shrink-0 items-center justify-center"><flux:icon name="nav-settings" variant="outline" class="size-4" /></span>
                <span class="nav-fade ms-2 flex-1 whitespace-nowrap text-start text-body">{{ $settings['label'] }}</span>
                @if ($settingsCount > 0)
                    <span class="nav-badge side-count" data-side-badge>{{ $badge($settingsCount) }}</span>
                @endif
            </button>

            <div
                id="side-settings-menu"
                class="side-menu absolute bottom-full start-3 z-50 max-h-[70dvh] w-64 overflow-y-auto rounded-surface border border-line-soft bg-card p-2 shadow-e3 min-[900px]:bottom-2 min-[900px]:start-full min-[900px]:ms-2"
                x-show="open"
                x-cloak
                x-transition.opacity.duration.150ms
            >
                <p class="px-3 py-1 text-caption font-semibold uppercase tracking-wider text-ink-3">{{ $settings['label'] }}</p>
                <ul class="space-y-1">
                    @foreach ($settings['items'] as $item)
                        @include('partials.side-nav-item')
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    @if ($showsInbox)
        <x-hr::assistant.launcher :link="$link" />
    @endif
</nav>

{{-- Before the first paint: the groups this person left open, and where the list was scrolled. Alpine finds them so and changes nothing. --}}
<script>
    (function () {
        var nav = document.querySelector('[data-side-nav]');
        try {
            JSON.parse(localStorage.getItem('hc-nav-groups') || '[]').forEach(function (group) {
                var toggle = nav.querySelector('[data-side-group-toggle="' + group + '"]');
                if (toggle) {
                    toggle.setAttribute('aria-expanded', 'true');
                    document.getElementById('nav-area-' + group).removeAttribute('x-cloak');
                }
            });
            nav.querySelector('.sidebar-scroll').scrollTop = Number(sessionStorage.getItem('hc-nav-scroll') || 0);
        } catch (e) {}
    })();
</script>

<div class="dk-side-scrim dk-scope" x-data x-on:click="window.hcSideNavClose?.()" data-side-scrim></div>
