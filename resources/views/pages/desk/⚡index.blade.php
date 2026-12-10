<?php

use App\Livewire\Concerns\Dashboard\ReadsDashboardWork;
use App\Livewire\Concerns\Home\HasHomeLayout;
use App\Support\Desk\PageCards;
use App\Support\Desk\Panels;
use App\Support\Desk\Shortcuts;
use App\Support\Home\HomeGroups;
use App\Support\Home\HomeLayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Models\Employee;

/**
 * The home screen, hc-hr's dashboard grid: the greeting, the sidebar's groups
 * as a filter (pages.desk._hub), then the viewer's tiles on a grid they shape
 * themselves (resources/js/home/home-screen.js): move, resize cell by cell,
 * pin, hide, minimise to the strip, open large, take out of the browser
 * (pages::desk.window). The layout is kept per user and role in home_layouts
 * (HasHomeLayout, App\Support\Home\HomeLayout).
 *
 * A tile is a card (its own Livewire component, drawn inside the tile with
 * inTile) or a button (an action or a page, Shortcuts). Pages opened from the
 * home screen load in Desk tabs above it (pages.desk._tabs).
 */
new #[Layout('layouts::desk'), Title('titles.dashboard')] class extends Component
{
    use HasHomeLayout;
    use ReadsDashboardWork;

    /**
     * Where the viewer works, shown under the greeting as hc-hr's home does
     * («position · job level · department · center»); null for an account
     * without an employee, without an active contract or without HR.
     */
    #[Computed]
    public function position(): ?string
    {
        $employeeId = auth()->user()->employee_id;

        /* Core does not depend on HR (User's doc): without the HR module there is no line. */
        if ($employeeId === null || ! class_exists(Employee::class)) {
            return null;
        }

        return Employee::positionSummary((int) $employeeId);
    }

    /**
     * Everything the page draws: the layout (hidden tiles included, Add offers
     * them), the cards that cannot be drawn (absent), the ready-made layouts and
     * which one the screen matches now.
     *
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $user = auth()->user();
        $tiles = $this->dashboardTiles();
        $layout = $this->dashboardLayout($tiles);
        $shown = array_column(array_filter($layout, fn (array $item): bool => ! $item['hidden']), 'key');
        $presets = $tiles->presets($user);

        return [
            'user' => $user,
            'tiles' => $tiles,
            'layout' => $layout,
            /* A card whose component is gone (a module switched off) is never drawn. */
            'absent' => array_values(array_filter(array_column($layout, 'key'), fn (string $key): bool => $tiles->isWidget($key) && $tiles->component($key) === null)),
            'apps' => app(Shortcuts::class)->for($user),
            'pageCards' => app(PageCards::class),
            'pages' => array_filter(array_combine($shown, array_map(fn (string $key): ?string => $tiles->page($user, $key), $shown))),
            'groups' => HomeGroups::for($user),
            'presets' => $presets,
            'presetLabels' => collect(app(Panels::class)->readyLayoutsFor($user))->mapWithKeys(fn (array $ready): array => [$ready['key'] => ['title' => $ready['title'], 'purpose' => $ready['purpose']]])->all(),
            'activePreset' => collect($presets)->search(fn (array $keys): bool => array_diff($keys, $shown) === [] && array_diff(array_filter($shown, $tiles->isWidget(...)), $keys) === []) ?: null,
            'customise' => request()->boolean('customise'),
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function visible(Builder $query, string $module): Builder
    {
        return $this->canView($module) ? $query : $query->whereRaw('1 = 0');
    }

    protected function canView(string $module): bool
    {
        return auth()->user()?->can("{$module}.view") === true;
    }
};
?>

@php
    /* The home screen (home-screen.js) gets the whole layout and keeps it in data-home: after Reset re-renders the page, the script takes the new layout from there. */
    $absentKeys = array_flip($absent);
    $home = [
        'layout' => $layout,
        'absent' => $absent,
        'bounds' => collect($layout)->mapWithKeys(fn (array $item): array => [$item['key'] => $tiles->bounds($item['key'])])->all(),
        'looks' => HomeLayout::LOOKS,
        'phoneHidden' => HomeLayout::PHONE_HIDDEN,
        'groups' => $tiles->groupTiles($user, array_column($layout, 'key')),
        'windowUrl' => route('dashboard.window', ['tile' => '__TILE__']),
        'defaults' => collect($tiles->defaults($user))->values()->mapWithKeys(fn (array $item, int $i): array => [$item['key'] => [$item['size'], $i]])->all(),
        'labels' => collect($layout)->mapWithKeys(fn (array $item): array => [$item['key'] => $tiles->label($item['key'], $user)])->all(),
        'editing' => $customise,
        'text' => [
            'tile' => __('home.tile'),
            'size' => __('home.size'),
            'resize' => __('home.resize'),
            'moved' => __('home.moved'),
            'resized' => __('home.resized'),
            'hidden' => __('home.hidden'),
            'minimised' => __('home.minimised_said'),
            'restored' => __('home.restored_said'),
            'added' => __('home.added'),
            'pinned' => __('home.pinned'),
            'unpinned' => __('home.unpinned'),
            'resetTitle' => __('home.reset_title'),
            'resetMessage' => __('home.reset_message'),
            'resetConfirm' => __('home.reset'),
            'presetTitle' => __('home.presets.confirm_title'),
            'presetMessage' => __('home.presets.confirm_message'),
            'presetConfirm' => __('home.presets.confirm'),
            'cancel' => __('home.cancel'),
            'nothing' => __('home.nothing'),
            'filtered' => __('home.filtered_said'),
            'layoutReset' => __('home.reset_menu.layout_done'),
            'undo' => __('home.undo'),
            'unfiltered' => __('home.unfiltered_said'),
        ],
    ];
@endphp

<div data-desk>
    {{-- What stands for each page on the home screen (route => tile key): the sidebar's "+" and drags read it (desk-items.js, desk-drop.js). --}}
    <script type="application/json" data-home-routes>@json(app(Panels::class)->itemsForRoutes($user))</script>

    @vite('resources/js/home/home-screen.js')

    {{-- Pages opened from the home screen load as tabs here, the home screen itself staying the first tab. --}}
    @include('pages.desk._tabs')

    <div class="hc-home-screen"
         x-data="hcHomeScreen"
         data-home="{{ json_encode($home, JSON_UNESCAPED_UNICODE) }}"
         x-on:keydown.escape.window="escape($event)">

        {{-- One row: the greeting and the clock, and while customising: Reset, Add, Done. --}}
        <section class="dk-hello" data-desk-hello>
            <div class="dk-hello-main">
                <h1 class="page-title">{{ rtrim($this->greeting(), '.!') }}</h1>
                @if ($this->position !== null)
                    <p class="dk-lede dk-hello-position" data-desk-position>{{ $this->position }}</p>
                @endif
                <p class="text-small text-ink-2" aria-live="polite" x-show="editing" x-cloak>{{ __('home.edit_lead') }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span class="flex flex-wrap items-center gap-2" x-show="editing" x-cloak>
                    <button type="button" x-on:click="reset()"
                            class="flex h-8 items-center gap-1.5 rounded-control px-3 text-small font-semibold text-ink hover:bg-hover">
                        <x-home.ic name="reset" class="size-4 text-ink-2" />{{ __('home.reset') }}
                    </button>
                    <button type="button" x-ref="add" data-desk-add x-on:click="openGallery()" x-bind:disabled="addable().length === 0"
                            class="flex h-8 items-center gap-1.5 rounded-control border border-line bg-card px-3 text-small font-semibold text-ink hover:bg-hover disabled:opacity-50">
                        <x-home.ic name="layout" class="size-4 text-ink-2" />{{ __('home.add') }}
                    </button>
                    <button type="button" x-ref="done" x-on:click="done()"
                            class="flex h-8 items-center gap-1.5 rounded-control bg-ink px-3 text-small font-semibold text-card hover:opacity-90">
                        <x-home.ic name="check" class="size-4" />{{ __('home.done') }}
                    </button>
                </span>

                {{-- The time and the date: drawn by the server, then ticking in the browser only. Latin digits in both languages. --}}
                <div class="dk-hello-clock" x-show="! editing" role="timer" aria-label="{{ __('desk.hello.clock') }}" data-hello-clock
                     x-data="{ time: @js(now()->format('H:i')), timer: null, tick() { this.time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: @js(config('app.timezone')) }).format(new Date()) }, init() { this.tick(); this.timer = setInterval(() => this.tick(), 15000) }, destroy() { clearInterval(this.timer) } }">
                    <span class="dk-hello-time" x-text="time" dir="ltr">{{ now()->format('H:i') }}</span>
                    <span class="dk-hello-date">{{ now()->translatedFormat(__('formats.date_long')) }}</span>
                </div>
            </div>
        </section>

        {{-- Late work, as hc-hr's late strip: loads after the page paints and shows only when something is late. --}}
        <livewire:desk.late-alert defer />

        {{-- The groups (they filter the grid), and beside them Customise and Reset to default: the layout only or everything (asks first). --}}
        <div x-show="! editing" class="flex items-start gap-2">
            <div class="min-w-0 flex-1">
                @include('pages.desk._hub')
            </div>
            <button type="button" x-ref="customise" x-on:click="startEdit()" data-testid="dashboard-customise"
                    class="flex h-8 shrink-0 items-center gap-2 rounded-full border border-line-soft bg-card px-3 text-small font-semibold text-ink hover:bg-hover">
                <x-home.ic name="layout" class="size-4 text-ink-2" />
                <span class="max-sm:sr-only">{{ __('home.customise') }}</span>
            </button>
            <div class="relative shrink-0" x-on:click.outside="resetMenu = false" x-on:keydown.escape.stop="resetMenu = false; $refs.resetButton.focus()">
                <button type="button" x-ref="resetButton" data-testid="dashboard-reset-menu"
                        x-on:click="resetMenu = ! resetMenu" aria-haspopup="menu" aria-controls="hc-reset-menu"
                        :aria-expanded="resetMenu.toString()"
                        class="flex h-8 items-center gap-2 rounded-full border border-line-soft bg-card px-3 text-small font-semibold text-ink hover:bg-hover">
                    <x-home.ic name="reset" class="size-4 text-ink-2" />
                    <span class="max-sm:sr-only">{{ __('home.reset_menu.label') }}</span>
                </button>
                <div id="hc-reset-menu" role="menu" x-show="resetMenu" x-cloak
                     aria-label="{{ __('home.reset_menu.label') }}"
                     class="absolute end-0 top-full z-30 mt-2 w-[min(20rem,calc(100vw-2rem))] rounded-surface border border-line bg-card p-1.5 shadow-e3">
                    <button type="button" role="menuitem" data-testid="dashboard-reset-layout" x-on:click="resetArrangement()"
                            class="block w-full rounded-control px-3 py-2 text-start hover:bg-hover">
                        <span class="block text-small font-bold text-ink">{{ __('home.reset_menu.layout') }}</span>
                        <span class="block text-caption text-ink-2">{{ __('home.reset_menu.layout_hint') }}</span>
                    </button>
                    <button type="button" role="menuitem" data-testid="dashboard-reset-all" x-on:click="resetAll()"
                            class="block w-full rounded-control px-3 py-2 text-start hover:bg-hover">
                        <span class="block text-small font-bold text-ink">{{ __('home.reset_menu.all') }}</span>
                        <span class="block text-caption text-ink-2">{{ __('home.reset_menu.all_hint') }}</span>
                    </button>
                </div>
            </div>
        </div>

        {{-- Ready-made layouts (the Desk's ready layouts), while customising. --}}
        @if ($presets !== [])
            <section class="mb-4" x-show="editing" x-cloak aria-labelledby="hc-presets-title" data-testid="dashboard-presets">
                <h2 id="hc-presets-title" class="mb-2 text-body font-bold text-ink">{{ __('home.presets.title') }}</h2>
                <div class="grid grid-cols-2 gap-2 lg:grid-cols-4">
                    @foreach ($presets as $id => $keys)
                        <button type="button" data-preset="{{ $id }}" x-on:click="applyPreset(@js($id))"
                                aria-pressed="{{ $activePreset === $id ? 'true' : 'false' }}"
                                @class([
                                    'rounded-surface border p-3 text-start hover:bg-hover',
                                    'border-ink bg-hover' => $activePreset === $id,
                                    'border-line-soft bg-card' => $activePreset !== $id,
                                ])>
                            <span class="block text-body font-bold text-ink">{{ $presetLabels[$id]['title'] ?? $id }}</span>
                            <span class="block text-small text-ink-2">{{ $presetLabels[$id]['purpose'] ?? '' }}</span>
                        </button>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- The strip: minimised cards, cards made smaller than their minimum, and shortcuts, each as its own icon. --}}
        <section class="hc-dock" x-ref="dock" aria-label="{{ __('home.minimised') }}" data-testid="dashboard-dock"
                 :class="{ 'hc-dock-empty': docked().length === 0 && ! editing }">
            <ul class="hc-dock-list">
                <template x-for="it in docked()" :key="it.key">
                    <li class="hc-dock-entry">
                        <button type="button" class="hc-dock-item" :data-key="it.key" x-on:click="dockClick(it.key)"
                                :aria-label="isShortcut(it.key) ? labelOf(it.key) : @js(__('home.restore', ['tile' => '__TILE__'])).replace('__TILE__', labelOf(it.key))">
                            <span class="hc-dock-icon" aria-hidden="true" x-html="dockIcon(it.key)"></span>
                            <span x-text="labelOf(it.key)"></span>
                        </button>
                        <button type="button" class="hc-dock-remove" x-show="editing" x-cloak x-on:click="remove(it.key)"
                                :aria-label="@js(__('home.hide', ['tile' => '__TILE__'])).replace('__TILE__', labelOf(it.key))">
                            <x-home.ic name="x" />
                        </button>
                    </li>
                </template>
            </ul>
        </section>

        {{-- The grid. Tiles are drawn once by the server (a hidden one not at all); moving, resizing and hiding only change them in place. --}}
        <div class="hc-home" data-drop="{{ __('home.drop') }}">
            <div class="hc-grid hc-guides" x-ref="guides" x-show="editing" x-cloak aria-hidden="true"></div>

            <div class="hc-grid" x-ref="grid" role="list" aria-label="{{ __('home.grid') }}" data-testid="dashboard-grid"
                 :class="{ editing, wiggle: wiggling, 'is-in': revealed }"
                 x-on:pointerdown="press($event)" x-on:pointermove="pressMove($event)"
                 x-on:pointerup="release()" x-on:pointerleave="release()" x-on:pointercancel="release()"
                 x-on:click.capture="swallowClick($event)"
                 x-on:contextmenu="if (editing || pressed) $event.preventDefault()">
                @foreach ($layout as $item)
                    @continue($item['hidden'] || isset($absentKeys[$item['key']]))
                    @include('pages.desk._tile', ['item' => $item])
                @endforeach
            </div>
        </div>

        {{-- Filtered to a group that has no card here: say so, with the way back. --}}
        <div class="hc-filter-empty" x-show="group && ! editing && filteredCount() === 0" x-cloak data-testid="dashboard-filter-empty">
            <p class="text-small text-ink-2">{{ __('home.filter_empty') }}</p>
            <button type="button" x-on:click="showAll()"
                    class="flex h-8 items-center rounded-control border border-line bg-card px-3 text-small font-semibold text-ink hover:bg-hover">{{ __('home.hub.show_all') }}</button>
        </div>

        <p id="hc-tile-hint" class="sr-only">{{ __('home.tile_hint') }}</p>
        <p id="hc-page-hint" class="sr-only">{{ __('home.page_hint') }}</p>
        <p class="sr-only" role="status" aria-live="polite" x-text="announcement"></p>

        {{-- A tile whose card could not load at all (the script puts this inside it). --}}
        <template x-ref="tileError">
            <div class="flex h-full flex-col items-center justify-center gap-3 rounded-surface border-[1.5px] border-dashed border-line bg-card p-4 text-center">
                <p class="text-body font-bold text-ink">{{ __('home.load_failed') }}</p>
                <button type="button" x-on:click="window.location.reload()"
                        class="flex h-8 items-center rounded-control bg-ink px-3 text-small font-semibold text-card">{{ __('home.retry') }}</button>
            </div>
        </template>

        {{-- Add: what can come back. A bottom sheet on phones, a panel on larger screens. --}}
        <div class="hc-sheet-back" x-show="gallery" x-cloak x-transition.opacity x-on:click.self="closeGallery()">
            <div class="hc-sheet" role="dialog" aria-modal="true" aria-labelledby="hc-gallery-title"
                 x-show="gallery" x-trap.noscroll="gallery" x-on:keydown.escape.stop.prevent="closeGallery()">
                <div class="flex items-center justify-between gap-3 border-b border-line-soft px-5 py-3">
                    <h2 id="hc-gallery-title" class="text-h4 font-extrabold text-ink">{{ __('home.add_title') }}</h2>
                    <button type="button" x-on:click="closeGallery()" aria-label="{{ __('home.close') }}"
                            class="flex size-8 items-center justify-center rounded-control text-ink-2 hover:bg-hover">
                        <x-home.ic name="x" class="size-4" />
                    </button>
                </div>

                <div class="overflow-y-auto p-3">
                    <template x-if="gallery">
                        <div class="grid gap-4">
                            @foreach (['widget' => 'cards', 'app' => 'shortcuts'] as $kind => $heading)
                                <section x-show="addable(@js($kind)).length > 0" aria-labelledby="hc-gallery-{{ $kind }}">
                                    <h3 id="hc-gallery-{{ $kind }}" class="px-2 pb-1 text-th font-bold text-ink-2">{{ __('home.'.$heading) }}</h3>
                                    <div class="grid gap-1">
                                        @foreach ($layout as $item)
                                            @continue(isset($absentKeys[$item['key']]) || $tiles->isApp($item['key']) !== ($kind === 'app'))
                                            <button type="button" class="hc-galitem" x-show="hidden(@js($item['key']))" x-on:click="add(@js($item['key']))">
                                                <span class="hc-appicon"><x-home.tile-icon :name="$tiles->icon($item['key'], $user)" /></span>
                                                <span class="min-w-0 flex-1 font-bold">{{ $tiles->label($item['key'], $user) }}</span>
                                                <x-home.ic name="plus" class="text-ink-2" />
                                            </button>
                                        @endforeach
                                    </div>
                                </section>
                            @endforeach
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</div>
