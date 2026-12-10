<?php

use App\Livewire\Concerns\Dashboard\ReadsDashboardAttention;
use App\Livewire\Concerns\Dashboard\ReadsDashboardWork;
use App\Livewire\Concerns\Dashboard\ReadsDeskDecisions;
use App\Livewire\Concerns\Desk\ArrangesPanels;
use App\Support\Desk\Destinations;
use App\Support\Desk\Panels;
use App\Support\Desk\ReadyLayoutSignals;
use App\Support\Desk\Shortcuts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Models\Employee;

/**
 * The Desk: one sentence that says what needs the viewer today, then the
 * panels they arranged (or their role's default) on a twelve-column grid.
 * Every change to the arrangement is saved on users.desk_layout at once.
 *
 * The grid holds three kinds of item: hand-made panels (their own
 * components), page cards (desk.panels.page) and buttons ("New …" actions
 * and page buttons, Shortcuts), drawn here by x-desk.tile without a
 * component of their own. Pages opened from the Desk load in Desk tabs
 * above the grid (pages.desk._tabs).
 */
new #[Layout('layouts::desk'), Title('titles.dashboard')] class extends Component
{
    use ArrangesPanels;
    use ReadsDashboardAttention;
    use ReadsDashboardWork;
    use ReadsDeskDecisions;

    /** The users.page_prefs key set once the first-run welcome is done with. */
    private const string WelcomedPref = 'desk.welcomed';

    /**
     * @return list<array{panel: string, size: string, cols: int, rows: int}>
     */
    #[Computed]
    public function layout(): array
    {
        return app(Panels::class)->layoutFor(auth()->user());
    }

    /**
     * The sidebar's groups as quick buttons under the greeting, as on hc-hr's
     * home (its group row): each opens a menu of the group's pages. Overview and
     * My Account are left out; they are the Desk itself and the avatar menu.
     *
     * @return list<array{group: string, label: string, icon: string, items: list<array{label: string, route: string, hero: string}>}>
     */
    #[Computed]
    public function quickGroups(): array
    {
        return collect(app(Destinations::class)->sidebarFor(auth()->user()))
            ->reject(fn (array $group): bool => in_array($group['group'], ['overview', 'you'], true) || $group['items'] === [])
            ->map(fn (array $group): array => [
                'group' => $group['group'],
                'label' => $group['label'],
                'icon' => $group['icon'],
                'items' => array_map(fn (array $item): array => ['label' => $item['label'], 'route' => $item['route'], 'hero' => $item['hero']], $group['items']),
            ])
            ->values()
            ->all();
    }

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
     * @return array<string, array{id: string, title: string, description: string, icon: string, size: string, register: string|null}>
     */
    #[Computed]
    public function library(): array
    {
        return app(Panels::class)->availableTo(auth()->user());
    }

    /**
     * What each sidebar page becomes when it is dragged onto the Desk
     * (resources/js/desk-drop.js): route => the item, its title and the
     * cell it starts at, and whether it is already on the Desk.
     *
     * @return array<string, array{item: string, title: string, kind: string, cols: int, rows: int, placed: bool}>
     */
    #[Computed]
    public function dropItems(): array
    {
        $panels = app(Panels::class);
        $library = $this->library;
        $placed = array_flip(array_column($this->layout, 'panel'));
        $items = [];

        foreach ($panels->itemsForRoutes(auth()->user()) as $route => $id) {
            $cell = $panels->sized($id, $library[$id]['size']);
            $items[$route] = ['item' => $id, 'title' => (string) $library[$id]['title'], 'kind' => $library[$id]['kind'], 'cols' => $cell['cols'], 'rows' => $cell['rows'], 'placed' => isset($placed[$id])];
        }

        return $items;
    }

    /**
     * The ready layouts the viewer is offered, for the Customize sheet.
     *
     * @return list<array{key: string, title: string, purpose: string, core: string, entries: list<array{panel: string, size: string, cols: int, rows: int}>}>
     */
    #[Computed]
    public function readyLayouts(): array
    {
        return app(Panels::class)->readyLayoutsFor(auth()->user());
    }

    /**
     * Each offered layout's live signal and the suggestion they lead to, asked
     * for by the Customize sheet when it opens. Never part of a render.
     *
     * @return array{signals: array<string, array{text: string, tone: string, count: int}>, suggestion: array{key: string|null, reason: string|null}}
     */
    #[Renderless]
    public function readySignals(ReadyLayoutSignals $reader): array
    {
        $user = auth()->user();
        $signals = $reader->for($user, $this->needsCount);

        return ['signals' => $signals, 'suggestion' => $reader->suggestionFor($user, $signals)];
    }

    /**
     * The viewer's first visit, read from the account (not the browser): they
     * are still on their role's starting Desk and have not dismissed the
     * welcome. Saving any arrangement ends it too (storeLayout).
     */
    #[Computed]
    public function firstRun(): bool
    {
        $user = auth()->user();

        return $user->desk_layout === null && ($user->page_prefs[self::WelcomedPref] ?? false) !== true;
    }

    /** The welcome's "Got it": never shown again, in any browser. */
    public function dismissWelcome(): void
    {
        $user = auth()->user();
        $user->forceFill(['page_prefs' => [...($user->page_prefs ?? []), self::WelcomedPref => true]])->saveQuietly();
        unset($this->firstRun);
    }

    /**
     * How many decisions wait on the viewer, and how many of those are late,
     * for the greeting: the same rows as the Needs you panel's This week view.
     *
     * @return array{total: int, late: int}
     */
    #[Computed]
    public function needsCount(): array
    {
        $week = $this->decisionsIn('week');

        return ['total' => $week->count(), 'late' => $week->where('late', true)->count()];
    }

    /**
     * The buttons the viewer may place, by item id, for drawing the ones on the Desk.
     *
     * @return array<string, array{id: string, key: string, kind: 'action'|'page', label: string, icon: string, route: string, href: string}>
     */
    #[Computed]
    public function buttons(): array
    {
        return app(Shortcuts::class)->for(auth()->user());
    }
    /**
     * Every change to the Desk is saved here.
     *
     * @param  list<array{panel: string, size: string, cols: int, rows: int}>|null  $layout
     */
    protected function storeLayout(?array $layout): void
    {
        $user = auth()->user();

        /* users.desk_panel_flags (the removed pin and collapse) and users.desk_quick_access (the removed Quick access) are no longer read or written. */
        $user->desk_layout = $layout === null ? null : array_values($layout);

        // Someone who has arranged their Desk has found their way around it: no first-run welcome after this.
        $user->page_prefs = [...($user->page_prefs ?? []), self::WelcomedPref => true];
        $user->save();
        unset($this->layout, $this->firstRun);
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

    protected function canViewFundingPosition(): bool
    {
        return $this->canView('funding-agreements') && $this->canView('transfers');
    }
};
?>

@php
    $layout = $this->layout;
    $buttons = $this->buttons;
    $placed = array_column($layout, 'panel');
    /* "More to add" counts panels and page cards; every page and action can also be a button, which would only inflate it. */
    $more = count(array_diff(array_keys(array_filter($this->library, fn (array $item): bool => in_array($item['kind'], ['panel', 'card'], true))), $placed));
    /* The Undo toast's sentence per kind (resources/js/desk-hero.js deskUndo), __X__ standing for the item. */
    $undoTexts = [
        'removed' => __('desk.panel_removed', ['panel' => '__X__']),
        'applied' => __('desk.ready.applied', ['layout' => '__X__']),
        'placed' => __('desk-workspace.placed', ['item' => '__X__']),
    ];
@endphp

<div data-desk x-data="deskUndo(@js($undoTexts))" x-on:dk-panel-removed="offer('removed', $event.detail)" x-on:dk-layout-applied="offer('applied', $event.detail)" x-on:dk-item-placed.window="offer('placed', $event.detail)" x-on:dk-desk-changed.window="$wire.$refresh()">
    {{-- Pages opened from the Desk load as tabs here, the Desk itself staying the first tab. --}}
    @include('pages.desk._tabs')

    <section class="dk-hello" data-desk-hello>
        <div class="dk-hello-main">
            <h1 class="page-title">{{ rtrim($this->greeting(), '.!') }}</h1>
            @if ($this->position !== null)
                <p class="dk-lede dk-hello-position" data-desk-position>{{ $this->position }}</p>
            @endif
        </div>

        {{-- The time and the date, as hc-hr's clock: drawn by the server, then ticking in the browser only (never calls the server). Latin digits in both languages. --}}
        <div class="dk-hello-clock" role="timer" aria-label="{{ __('desk.hello.clock') }}" data-hello-clock
             x-data="{ time: @js(now()->format('H:i')), timer: null, tick() { this.time = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: @js(config('app.timezone')) }).format(new Date()) }, init() { this.tick(); this.timer = setInterval(() => this.tick(), 15000) }, destroy() { clearInterval(this.timer) } }">
            <span class="dk-hello-time" x-text="time" dir="ltr">{{ now()->format('H:i') }}</span>
            <span class="dk-hello-date">{{ now()->translatedFormat(__('formats.date_long')) }}</span>
        </div>

        {{-- Quick buttons: the sidebar's groups, each opening its pages (hc-hr's group row). --}}
        @if ($this->quickGroups !== [])
            <nav class="dk-start" aria-label="{{ __('desk.hello.groups') }}" data-desk-groups>
                <div class="dk-start-row">
                    @foreach ($this->quickGroups as $group)
                        <flux:dropdown position="bottom" align="start" wire:key="hello-group-{{ $group['group'] }}">
                            <button type="button" class="dk-start-btn" data-desk-group="{{ $group['group'] }}">
                                <flux:icon :name="$group['icon']" variant="outline" class="dk-start-ic" /><span>{{ $group['label'] }}</span>
                                <flux:icon.chevron-down variant="micro" class="dk-start-chev" />
                            </button>
                            <flux:menu>
                                @foreach ($group['items'] as $item)
                                    <flux:menu.item :href="route($item['route'])" wire:navigate :icon="$item['hero']">{{ $item['label'] }}</flux:menu.item>
                                @endforeach
                            </flux:menu>
                        </flux:dropdown>
                    @endforeach
                </div>
            </nav>
        @endif
    </section>

    {{-- Late work, as hc-hr's late strip: loads after the Desk paints and shows only when something is late. --}}
    <livewire:desk.late-alert defer />

    {{-- First visit (read from the account, so it shows once in any browser): what the Desk is and how to shape it. --}}
    @if ($this->firstRun)
        <div class="dk-hint dk-welcome" role="note" data-desk-welcome>
            <span class="dk-live" aria-hidden="true"></span>
            <div class="dk-welcome-t">
                <p>{{ __('desk.welcome.title') }}</p>
                <p class="dk-welcome-lede">{{ __('desk.welcome.lede') }}</p>
            </div>
            <div class="dk-welcome-acts">
                <button type="button" class="dk-btn dk-sm" x-on:click="$dispatch('dk-customize-open', { pane: 'layouts' })" data-desk-welcome-layouts>{{ __('desk.welcome.layouts') }}</button>
                <button type="button" class="dk-btn dk-sm dk-primary" wire:click="dismissWelcome" data-desk-welcome-dismiss>{{ __('desk-cards.edit.got_it') }}</button>
            </div>
        </div>
    @endif

    {{-- Nothing on the Desk at all: say so, and how to fill it. --}}
    @if ($layout === [])
        <div class="dk-pempty dk-desk-empty" role="note" data-desk-empty>
            <p class="dk-desk-empty-t">{{ __('desk.empty_desk.title') }}</p>
            <p>{{ __('desk.empty_desk.lede') }}</p>
            <button type="button" class="dk-btn dk-primary" x-on:click="$dispatch('dk-customize-open', { pane: 'layouts' })">{{ __('desk.empty_desk.action') }}</button>
        </div>
    @endif

    {{-- What each sidebar page becomes when dragged onto the Desk (desk-drop.js). --}}
    <script type="application/json" data-desk-routes>@json($this->dropItems)</script>
    {{-- Below 1280px a true row keeps together: each such panel reads its --narrow-<id> from here (x-desk.panel, desk-grid.css). --}}
    <div class="dk-grid" id="dk-grid" @if (($narrow = app(Panels::class)->narrowSpansOf($layout)) !== []) style="{{ collect($narrow)->map(fn (int $span, string $panel): string => "--narrow-{$panel}:{$span}")->implode(';') }}" @endif data-desk-grid data-desk-drop data-drop-text="{{ __('desk-workspace.drop_here', ['item' => '__I__']) }}">
        {{-- Each panel loads right after the Desk paints (defer): the page never waits for its slowest panel, and one that fails says so in its own cells (desk-load.js). --}}
        @foreach ($layout as $i => $entry)
            @php
                $kind = $this->library[$entry['panel']]['kind'] ?? 'panel';
            @endphp
            @if ($kind === 'card')
                <livewire:desk.panels.page defer :card="$entry['panel']" :size="$entry['size']" :grid-cols="$entry['cols']" :grid-rows="$entry['rows']" :index="$i" :total="count($layout)" :wire:key="'panel-'.$entry['panel']" />
            @elseif (isset($buttons[$entry['panel']]))
                <x-desk.tile :entry="$entry" :button="$buttons[$entry['panel']]" :index="$i" :total="count($layout)" wire:key="panel-{{ $entry['panel'] }}" />
            @elseif (($moduleComponent = app(Panels::class)->moduleComponentOf($entry['panel'])) !== null)
                {{-- A module's panel (e.g. an HR card "hr-…"): drawn by the module's own component (ModuleRegistry). --}}
                <livewire:is defer :component="$moduleComponent" :card="$entry['panel']" :size="$entry['size']" :grid-cols="$entry['cols'] ?? 0" :grid-rows="$entry['rows'] ?? 0" :index="$i" :total="count($layout)" :wire:key="'panel-'.$entry['panel']" />
            @else
                <livewire:is defer :component="'desk.panels.'.$entry['panel']" :size="$entry['size']" :grid-cols="$entry['cols'] ?? 0" :grid-rows="$entry['rows'] ?? 0" :index="$i" :total="count($layout)" :wire:key="'panel-'.$entry['panel']" />
            @endif
        @endforeach
    </div>

    {{-- Outside the dense grid so it can never be backfilled into a gap: always the last card, and only while a panel is left to add. --}}
    @if ($more > 0)
        <div class="dk-grid dk-grid-tail">
            <button type="button" class="dk-addtile" x-on:click="$dispatch('dk-customize-open')" data-desk-add>
                <x-desk.icon name="plus" />
                <span>{{ __('desk.add_item') }}</span>
                <small>{{ trans_choice('desk.more_available', $more, ['count' => $more]) }}</small>
            </button>
        </div>
    @endif

    @include('pages.desk._customize-sheet')

    {{-- One Undo toast for the latest change (a panel removed, a ready layout applied, something placed on the Desk); deskUndo says what and how long. --}}
    <div class="dk-undo" role="status" aria-live="polite" x-show="undo" x-cloak x-transition.opacity data-desk-undo>
        <span x-text="text()"></span>
        <button type="button" class="dk-btn dk-sm" x-on:click="run()" data-desk-undo-run><x-desk.icon name="undo" />{{ __('desk.undo') }}</button>
        <button type="button" class="dk-iconbtn dk-sm" x-on:click="close()" aria-label="{{ __('common.close') }}"><x-desk.icon name="x" /></button>
        <span class="dk-undo-timer" x-effect="if (undo) { $el.style.setProperty('--dk-undo-ms', undo.ms + 'ms'); undo.at; $el.style.animation = 'none'; $el.offsetWidth; $el.style.animation = '' }" aria-hidden="true"></span>
    </div>
</div>
