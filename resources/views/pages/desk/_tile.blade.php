{{--
    One tile of the home grid (pages::desk.index), ported from hc-hr's
    dashboard tile. The tile is the grid cell: its size comes from the layout
    (C×R cells) and it is the size container "tile" for the card inside
    (resources/css/home.css). A card is its Livewire component
    (HomeLayout::component), loaded after the page with inTile, so x-desk.panel fills
    the tile instead of drawing its own Desk cell. A button (an action or a page
    shortcut, Shortcuts) is a link; made big, a page that has a page card
    (PageCards) shows that card under its link.

    Behaviour lives in resources/js/home/home-screen.js: nothing in it right
    now (data-tile-empty) closes the tile; made small it is an icon that opens
    the card in a side panel; pin, minimise to the strip, maximise and pop out
    sit on every card; the grips resize it cell by cell.

    Expects $item, $tiles, $user, $apps, $pages, $pageCards.
--}}
@php
    $key = $item['key'];
    $isApp = $tiles->isApp($key);
    $label = $tiles->label($key, $user);
    [$cols, $rows] = array_map('intval', explode('x', $item['size']));
    $k = \Illuminate\Support\Js::from($key);
    $page = $isApp ? null : ($pages[$key] ?? null);
    $hasCard = $tiles->hasCard($key);
    $panelId = 'hc-panel-'.preg_replace('/[^A-Za-z0-9-]+/', '-', $key);
    $titleId = $panelId.'-title';
@endphp

<div @class(['hc-tile', 'is-app' => $isApp, 'is-widget' => ! $isApp, 'pinned' => $item['pinned']])
     role="listitem"
     data-key="{{ $key }}"
     @if ($page) data-page="{{ $page }}" @endif
     style="--c: {{ $cols }}; --r: {{ $rows }};"
     :style="span({{ $k }})"
     :class="{ pinned: pinned({{ $k }}), resizing: resizing === {{ $k }}, out: outKey === {{ $k }}, mini: mini({{ $k }}), closed: closed({{ $k }}), parked: parked({{ $k }}), peek: peek === {{ $k }} }"
     :data-cols="shown({{ $k }})[0]"
     :data-rows="shown({{ $k }})[1]"
     :data-look="styleOf({{ $k }}) || null"
     x-show="shownHere({{ $k }}) && ! closed({{ $k }})"
     :tabindex="editing ? 0 : null"
     :aria-label="editing ? tileLabel({{ $k }}) : null"
     :aria-describedby="editing ? 'hc-tile-hint' : null"
     x-on:keydown="if (editing && $event.target === $el) moveKey($event, {{ $k }})"
     wire:key="tile-{{ $key }}">

    {{-- Edit controls: hide outside the top start corner; pin inside the tile. --}}
    <button type="button" class="hc-tbtn hc-t-remove" x-show="editing" x-cloak
            x-on:click="remove({{ $k }})" aria-label="{{ __('home.hide', ['tile' => $label]) }}">
        <x-home.ic name="x" />
    </button>

    @unless ($isApp)
        <button type="button" class="hc-tbtn hc-t-pin" x-show="editing" x-cloak
                x-on:click="togglePin({{ $k }})" :aria-pressed="pinned({{ $k }})"
                aria-label="{{ __('home.pin', ['tile' => $label]) }}">
            <x-home.ic name="pin" />
        </button>

        {{-- Made small: an icon. One click opens the card in the side panel, two its page. --}}
        <button type="button" class="hc-wmini" :inert="editing"
                x-on:click="peekSoon($event, {{ $k }})" x-on:dblclick.stop="miniPage({{ $k }})"
                aria-haspopup="dialog" aria-controls="{{ $panelId }}" :aria-expanded="(peek === {{ $k }}).toString()"
                @if ($page) aria-describedby="hc-page-hint" @endif>
            <span class="hc-appicon"><x-home.tile-icon :name="$tiles->icon($key, $user)" /></span>
            <span class="hc-appname">{{ $label }}</span>
        </button>

        {{-- Nothing in it right now: one closed line. --}}
        <div class="hc-tile-line" aria-hidden="true">
            <span class="hc-tile-line-ico"><x-home.tile-icon :name="$tiles->icon($key, $user)" /></span>
            <b class="hc-tile-line-name">{{ $label }}</b>
            <span class="hc-tile-line-text" x-text="closedText({{ $k }})"></span>
        </div>
    @endunless

    {{-- Window controls at rest, on every tile: pin, minimise to the strip, maximise in the panel, out of the browser. --}}
    <div class="hc-wctl" x-show="! editing && ! mini({{ $k }})" x-cloak>
        <button type="button" class="hc-w-pin" x-on:click="togglePin({{ $k }})" :aria-pressed="pinned({{ $k }}).toString()"
                aria-label="{{ __('home.pin', ['tile' => $label]) }}"
                :title="pinned({{ $k }}) ? @js(__('home.unpin_short')) : @js(__('home.pin_short'))">
            <x-home.ic name="pin" />
        </button>
        <button type="button" class="hc-w-min" x-on:click="minimise({{ $k }})"
                aria-label="{{ __('home.minimise', ['tile' => $label]) }}" title="{{ __('home.minimise_short') }}">
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3.5 8h9" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" /></svg>
        </button>
        {{-- Not for a card with one size only (the weather, date and time): nothing more to show large. --}}
        @if ($tiles->canResize($key))
            <button type="button" class="hc-w-max" x-on:click="maximise({{ $k }})"
                    aria-haspopup="dialog" aria-controls="{{ $panelId }}" :aria-expanded="(peek === {{ $k }} && maxKey === {{ $k }}).toString()"
                    aria-label="{{ __('home.maximise', ['tile' => $label]) }}" title="{{ __('home.maximise_short') }}">
                <svg viewBox="0 0 16 16" aria-hidden="true"><rect x="3" y="3" width="10" height="10" rx="2" fill="none" stroke="currentColor" stroke-width="1.8" /></svg>
            </button>
        @endif
        <button type="button" class="hc-w-out" x-on:click="popOut({{ $k }})"
                :aria-haspopup="canFloat ? 'menu' : null" :aria-expanded="canFloat ? (outKey === {{ $k }}).toString() : null"
                aria-label="{{ __('home.window.out', ['tile' => $label]) }}" title="{{ __('home.window.out_short') }}">
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M9.5 2.5h4v4M13.5 2.5 8 8M11.5 9.5v3a1 1 0 0 1-1 1h-7a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1h3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
        </button>
        <div class="hc-wout" role="menu" x-show="outKey === {{ $k }}" x-cloak x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from"
             aria-label="{{ __('home.window.out_short') }}"
             x-on:click.outside="if (outKey === {{ $k }}) outKey = null"
             x-on:keydown.escape.stop="outKey = null">
            <button type="button" role="menuitem" x-on:click="floatOnTop({{ $k }})" data-out="float">
                {{ __('home.window.float') }}<span>{{ __('home.window.float_hint') }}</span>
            </button>
            <button type="button" role="menuitem" x-on:click="openWindow({{ $k }})" data-out="window">
                {{ __('home.window.new') }}<span>{{ __('home.window.new_hint') }}</span>
            </button>
        </div>
    </div>

    @if ($tiles->canResize($key))
        {{-- The bottom inline-end grip is the keyboard control; a pointer finds the same corner inside each of the four corners. --}}
        <button type="button" class="hc-grip" data-corner="end-end" x-show="! pinned({{ $k }}) && (editing || ! closed({{ $k }}))" x-cloak
                x-on:pointerdown="resizeStart($event, {{ $k }}, 'end-end')"
                x-on:keydown="resizeKey($event, {{ $k }})"
                :aria-label="resizeLabelFor({{ $k }})"
                title="{{ __('home.resize_hint') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 4v6a9 9 0 0 1-9 9H4" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
        </button>
        @foreach (['start-start', 'start-end', 'end-start'] as $corner)
            <span class="hc-grip hc-grip-more" data-corner="{{ $corner }}" aria-hidden="true"
                  x-show="! pinned({{ $k }}) && (editing || ! closed({{ $k }}))" x-cloak
                  x-on:pointerdown="resizeStart($event, {{ $k }}, @js($corner))"
                  title="{{ __('home.resize_hint') }}">
                <svg viewBox="0 0 24 24"><path d="M19 4v6a9 9 0 0 1-9 9H4" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
            </span>
        @endforeach
        <span class="hc-sizebadge num" x-show="resizing === {{ $k }}" x-cloak x-text="resizeLabel" aria-hidden="true"></span>
    @endif

    {{-- The card. For a card tile it is also its side panel (a popover, a dialog only while open). --}}
    <div class="hc-tile-body" :inert="editing"
         @unless ($isApp)
             :class="{ 'is-max': maxKey === {{ $k }} }"
             id="{{ $panelId }}" popover="manual" tabindex="-1"
             :role="peek === {{ $k }} ? 'dialog' : null"
             :aria-modal="peek === {{ $k }} ? 'false' : null"
             :aria-label="peek === {{ $k }} ? @js($label) : null"
         @endunless>
        @unless ($isApp)
            <button type="button" class="hc-panel-close" x-on:click="closePeek()" aria-label="{{ __('home.panel_close', ['tile' => $label]) }}">
                <x-home.ic name="x" />
            </button>
        @endunless

        @if ($isApp)
            @php
                $app = $apps[$key];
                $href = $app['href'];
                /* A page with a page card (PageCards) shows that card when the button is made big. */
                $appCard = $app['kind'] === 'page' && $pageCards->has($app['route']) && $pageCards->allows($user, $app['route'])
                    ? \App\Support\Desk\PageCards::idFor($app['route'])
                    : null;
            @endphp
            <a class="hc-app" href="{{ $href }}"
               @if ($hasCard)
                   aria-haspopup="dialog" aria-controls="{{ $panelId }}" :aria-expanded="(peek === {{ $k }}).toString()"
                   aria-describedby="hc-page-hint" x-on:dblclick.prevent="miniPage({{ $k }})"
               @else
                   wire:navigate
               @endif>
                <div class="hc-appicon">
                    <x-home.tile-icon :name="$app['icon']" />
                </div>
                <span class="hc-appname">{{ $label }}</span>
            </a>

            @if ($hasCard)
                {{-- Made big, the button is a small card; the same card is its side panel. --}}
                <div class="hc-appcard" id="{{ $panelId }}" popover="manual" tabindex="-1"
                     :role="peek === {{ $k }} ? 'dialog' : null"
                     :aria-modal="peek === {{ $k }} ? 'false' : null"
                     aria-labelledby="{{ $titleId }}">
                    <button type="button" class="hc-panel-close" x-on:click="closePeek()" aria-label="{{ __('home.panel_close', ['tile' => $label]) }}">
                        <x-home.ic name="x" />
                    </button>
                    <a class="hc-ach" href="{{ $href }}" wire:navigate id="{{ $titleId }}">
                        <span class="hc-appicon"><x-home.tile-icon :name="$app['icon']" /></span>
                        <span class="hc-ach-name">{{ $label }}</span>
                        <x-home.ic name="arrow" class="hc-ach-go rtl:-scale-x-100" aria-hidden="true" />
                        <span class="sr-only">{{ __('home.page_open_link') }}</span>
                    </a>
                    @if ($appCard !== null)
                        @livewire('desk.panels.page', ['lazy' => true, 'inTile' => true, 'card' => $appCard], key('ac-'.$key))
                    @endif
                </div>
            @endif
        @else
            {{-- After the page has painted, all the cards in one request: they arrive together and the grid settles once (home-screen.js reveal()). --}}
            @livewire($tiles->component($key), ['defer.bundle' => true, 'inTile' => true] + $tiles->componentParams($key), key('w-'.$key))
        @endif
    </div>
</div>
