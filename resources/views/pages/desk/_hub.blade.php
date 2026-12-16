{{--
    The home screen's groups (hc-hr's dashboard hub, App\Support\Home\HomeGroups):
    the sidebar's groups in one Categories menu, several at once. Picking one
    filters the grid to its own cards (HomeLayout::groupTiles, home-screen.js
    `group`, told by the hc-hub-filter event) and opens a strip under the row
    with the group's pages; the strip pushes the grid down rather than covering
    it. My Layout, or "Show all cards", shows every card again. Only the view
    changes, never the layout. hc-hr's strip also showed each group's figures;
    the hub has none, so the strip is its pages and the way to the group's page.

    Expects $groups (HomeGroups::for).
--}}
<nav class="mb-3" aria-label="{{ __('home.hub.label') }}" data-testid="dashboard-hub"
     x-data="{
        current: [],
        open: false,
        labels: @js(array_column($groups, 'label', 'id')),
        on(id) {
            return this.current.includes(id);
        },
        toggle(id) {
            this.current = this.on(id) ? this.current.filter((g) => g !== id) : [...this.current, id];
            this.tell();
        },
        clear() {
            this.current = [];
            this.tell();
        },
        tell() {
            window.dispatchEvent(new CustomEvent('hc-hub-filter', { detail: { groups: [...this.current] } }));
        },
        go(href) {
            if (window.hcDeskTabs?.open) { window.hcDeskTabs.open(href) } else { Livewire.navigate(href) }
        },
     }"
     x-on:hc-hub-cleared.window="current = []">
    <div class="flex flex-wrap items-stretch gap-2">
        {{-- My Layout: the viewer's own cards, unfiltered. Pressed while no category filters the grid; a click clears the ones that do. --}}
        <button type="button" data-hub="my-layout"
                x-on:click="clear()"
                :aria-pressed="(current.length === 0).toString()"
                :class="current.length === 0 ? 'bg-hover' : 'bg-card hover:bg-hover'"
                class="flex h-(--control-h) items-center gap-2 rounded-full border border-(--line-2) px-3 text-start font-semibold text-ink">
            <x-home.ic name="layout" class="size-5 shrink-0 text-ink-2" />
            <span class="truncate text-body">{{ __('home.hub.my_layout') }}</span>
        </button>

        @if ($groups !== [])
            <div class="relative"
                 x-on:click.outside="open = false"
                 x-on:keydown.escape.stop="open = false; $refs.categories.focus()">
                <button type="button" x-ref="categories" data-testid="dashboard-categories"
                        x-on:click="open = ! open" aria-haspopup="menu" aria-controls="hc-categories-menu"
                        :aria-expanded="open.toString()"
                        :class="current.length ? 'bg-hover' : 'bg-card hover:bg-hover'"
                        class="flex h-(--control-h) items-center gap-2 rounded-full border border-(--line-2) px-3 text-start font-semibold text-ink">
                    <span class="truncate text-body">
                        {{ __('home.hub.categories') }}<span x-show="current.length" x-cloak x-text="current.length === 1 ? ': ' + labels[current[0]] : ' (' + current.length + ')'"></span>
                    </span>
                    <x-home.ic name="chevron" class="size-4 shrink-0 text-ink-2 transition-transform" x-bind:class="open ? '-rotate-90' : 'rotate-90'" />
                </button>

                <div id="hc-categories-menu" role="menu" x-show="open" x-cloak x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from"
                     aria-label="{{ __('home.hub.categories') }}"
                     class="absolute start-0 top-full z-30 mt-2 w-[min(16rem,calc(100vw-2rem))] rounded-surface border border-line bg-card p-1.5 shadow-e3">
                    @foreach ($groups as $group)
                        <button type="button" role="menuitemcheckbox" data-hub="{{ $group['id'] }}"
                                x-on:click="toggle(@js($group['id']))"
                                x-on:dblclick.prevent="go(@js($group['href']))"
                                :aria-checked="on(@js($group['id'])).toString()"
                                aria-controls="hub-card-{{ $group['id'] }}"
                                :class="on(@js($group['id'])) && 'bg-hover'"
                                class="flex min-h-11 w-full items-center gap-2 rounded-control px-3 text-start text-small font-semibold text-ink hover:bg-hover">
                            <flux:icon :name="$group['icon']" variant="outline" class="size-5 shrink-0 text-ink-2" />
                            <span class="min-w-0 flex-1 truncate">{{ $group['label'] }}</span>
                            <span class="flex shrink-0" x-show="on(@js($group['id']))" x-cloak><x-home.ic name="check" class="size-4 text-ink" /></span>
                        </button>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    @foreach ($groups as $group)
        <section id="hub-card-{{ $group['id'] }}" wire:key="hub-card-{{ $group['id'] }}" data-hub-card="{{ $group['id'] }}"
                 x-show="on(@js($group['id']))" x-cloak
                 aria-label="{{ $group['label'] }}"
                 class="mt-2 rounded-surface border border-line-soft bg-card p-4">
            <h2 class="mb-2 text-body font-bold text-ink">{{ $group['label'] }}</h2>
            <h3 class="mb-1 text-caption font-semibold text-ink-3">{{ __('home.hub.pages') }}</h3>
            <ul class="grid max-h-56 gap-0.5 overflow-y-auto sm:grid-cols-2" role="list">
                @foreach ($group['pages'] as $page)
                    <li>
                        <a href="{{ $page['href'] }}" wire:navigate data-hub-page="{{ $page['id'] }}"
                           class="flex min-h-9 items-center rounded-control px-2 text-small font-medium text-ink hover:bg-hover">{{ $page['label'] }}</a>
                    </li>
                @endforeach
            </ul>

            <div class="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-line-soft pt-3">
                <button type="button" data-hub-clear x-on:click="clear()"
                        class="flex h-8 items-center gap-1.5 rounded-control px-3 text-small font-semibold text-ink hover:bg-hover">
                    <x-home.ic name="x" class="size-4 text-ink-2" />{{ __('home.hub.show_all') }}
                </button>
                <a href="{{ $group['href'] }}" wire:navigate
                   class="flex h-8 items-center rounded-control bg-ink px-3 text-small font-semibold text-card hover:opacity-90">{{ __('home.hub.open_page', ['page' => $group['page']]) }}</a>
            </div>
        </section>
    @endforeach
</nav>
