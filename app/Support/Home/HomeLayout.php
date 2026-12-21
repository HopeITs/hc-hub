<?php

declare(strict_types=1);

namespace App\Support\Home;

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Access\ViewAsRole;
use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use App\Support\Desk\Panels;
use App\Support\Desk\Shortcuts;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/**
 * The home screen's tiles, ported from hc-hr's Dashboard\DashboardLayout with
 * the same public names and the same item shape, so home-screen.js reads it
 * unchanged. The catalogue is the Desk's (Panels::availableTo): hand-made
 * panels, module panels (hr-…, media-…) and page cards (p-…) are widgets;
 * buttons (a-…, g-…, Shortcuts) are the "apps".
 *
 * A layout is a list of items in display order:
 * {key, size: "CxR", pinned, hidden, style?, fixed?, min?, at?: [col, row]}.
 * It is kept per user and role (roleKey) in home_layouts and always read
 * through clean(), which drops what the person may no longer see.
 */
final class HomeLayout
{
    public const int MAX_ITEMS = 120;

    /**
     * The id prefix of a button (an "app"): actions; Shortcuts::PagePrefix is the other.
     */
    public const string APP_PREFIX = Shortcuts::ActionPrefix;

    /**
     * Tiles drawn in more than one look (style): none on the hub yet.
     *
     * @var array<string, list<string>>
     */
    public const array LOOKS = [];

    /**
     * Tiles left off the phone's grid: none on the hub yet.
     *
     * @var list<string>
     */
    public const array PHONE_HIDDEN = [];

    /**
     * What may be waiting on someone: first on a layout that never had them,
     * and in every group's filter.
     */
    private const array ALERTS = ['needs', 'overdue'];

    /**
     * First on a layout that never had them, before the alerts, so they sit in
     * the start corner (hc-hr DashboardLayout::LEADS): the weather, date and time.
     */
    private const array LEADS = ['hr-glance'];

    /**
     * One size only, [columns, rows] (hc-hr DashboardLayout::SIZED): never
     * resized, by the grips or in Customise, and never grown into a gap.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const array SIZED = ['hr-glance' => [4, 2]];

    /**
     * Everyone's first home screen, as the Super Admin arranged it on
     * 2026-12-21: key => "CxR", in the order it packs into, with `true` for a
     * size kept as is (`fixed`). A tile the person may not see is skipped and
     * the rest pack up into its place.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    public const array DEFAULT_SCREEN = [
        'hr-glance' => ['4x2', true],
        'p-admin-cities' => ['8x4', false],
        'g-hr-contracts' => ['4x5', true],
        'g-reviews' => ['8x3', true],
        'g-notification-settings-edit' => ['12x5', true],
        'hr-decisions' => ['12x4', false],
        'needs' => ['6x4', false],
        'overdue' => ['6x4', false],
        'hr-news' => ['4x4', false],
        'hr-ending-contracts' => ['4x4', false],
        'flow' => ['12x2', false],
        'reviews' => ['6x4', false],
        'coming' => ['4x4', false],
        'projects' => ['12x4', false],
        'tasks' => ['6x4', false],
        'hr-clock' => ['3x4', false],
        'hr-attention' => ['3x3', false],
        'hr-leave-balance' => ['4x4', false],
    ];

    /**
     * Panels whose own content needs more than the usual smallest card
     * (Panels::MinCols x Panels::MinRows) before it is drawn rather than an icon.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    private const array CARD_SIZES = [
        'glance' => [6, 2],
        'flow' => [6, 2],
    ];

    /**
     * The Desk's hand-made panels (components/desk/panels), drawn by desk.panels.<id>.
     */
    private const array HAND_MADE = ['needs', 'tasks', 'glance', 'flow', 'todo', 'overdue', 'waiting', 'coming', 'projects', 'pipeline', 'money', 'transfers', 'matrix', 'validate', 'templates', 'reviews', 'plan-milestones', 'deliverables', 'myteam', 'targets', 'duties', 'donors'];

    /**
     * @var array<string, list<array<string, mixed>>|null>
     */
    private array $storedMemo = [];

    /**
     * Each card's Desk size (S…XL), as read from the catalogue in this request.
     *
     * @var array<string, string>
     */
    private array $deskSizes = [];

    public function __construct(private readonly Panels $panels) {}

    /**
     * The role a layout is stored under: the role being viewed as, else the
     * first real role by name; "none" without a role.
     */
    public static function roleKey(User $user): string
    {
        return ViewAsRole::viewing($user)?->name ?? ViewAsRole::realRoles($user)->first()?->name ?? 'none';
    }

    /**
     * The hub keeps no role families: a layout's role is its family.
     */
    public function family(User $user): string
    {
        return self::roleKey($user);
    }

    /**
     * The buttons this person may use, keyed by tile key.
     *
     * @return array<string, array{id: string, label: string, route: string, params: array<string, mixed>, icon: string, counter: ?string}>
     */
    public function apps(User $user): array
    {
        $apps = [];

        foreach (app(Shortcuts::class)->for($user) as $key => $button) {
            $apps[$key] = ['id' => $button['key'], 'label' => $button['label'], 'route' => $button['route'], 'params' => [], 'icon' => $button['icon'], 'counter' => null];
        }

        return $apps;
    }

    /**
     * The saved layout, or null when none is saved.
     *
     * @return list<array<string, mixed>>|null
     */
    public function stored(User $user): ?array
    {
        $memo = $user->getKey().'|'.self::roleKey($user);

        if (! array_key_exists($memo, $this->storedMemo)) {
            $stored = SavedHomeLayout::query()
                ->where('user_id', $user->getKey())
                ->where('role', self::roleKey($user))
                ->value('layout');

            $stored = is_string($stored) ? json_decode($stored, true) : $stored;
            $this->storedMemo[$memo] = is_array($stored) ? array_values($stored) : null;
        }

        return $this->storedMemo[$memo];
    }

    /**
     * The tiles shown on this person's home screen, in order: what counts as
     * "on the desk" for the sidebar's "+", the Ask bar and "Add to desk".
     *
     * @return list<string>
     */
    public function shown(User $user): array
    {
        return array_values(array_column(array_filter($this->clean($user, $this->stored($user)), fn (array $item): bool => ! $item['hidden']), 'key'));
    }

    /**
     * Put one tile on the home screen, or take it off, from outside it (the
     * sidebar "+" or drag, the Ask bar, "Add to desk"). Shown, it comes last,
     * as the home screen's own Add puts it; taken off, it is hidden and stays
     * in Add. The layout is saved only when something changes. False when the
     * person may not have the tile (or it is past MAX_ITEMS).
     */
    public function place(User $user, string $key, bool $shown = true): bool
    {
        $layout = $this->clean($user, $this->stored($user));
        $at = array_search($key, array_column($layout, 'key'), true);

        if ($at === false) {
            return false;
        }

        $item = $layout[$at];

        if ($item['hidden'] === ! $shown) {
            return true;
        }

        unset($item['min'], $item['at']);
        $item['hidden'] = ! $shown;

        if ($shown) {
            array_splice($layout, $at, 1);
            $layout[] = $item;
        } else {
            $layout[$at] = $item;
        }

        $this->store($user, $layout);

        return true;
    }

    /**
     * Save a layout as this person's own for their role, read through clean().
     *
     * @param  array<mixed>  $layout
     */
    public function store(User $user, array $layout): void
    {
        SavedHomeLayout::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'role' => self::roleKey($user)],
            ['layout' => $this->clean($user, array_values($layout))],
        );

        $this->forgetStored($user);
    }

    /**
     * After a write in this request, so the next read sees it.
     */
    public function forgetStored(User $user): void
    {
        unset($this->storedMemo[$user->getKey().'|'.self::roleKey($user)]);
    }

    /**
     * Keys this person may use, in the Desk library's order.
     *
     * @return list<string>
     */
    public function available(User $user): array
    {
        return array_keys($this->catalogue($user));
    }

    public function allowed(User $user, string $key): bool
    {
        return isset($this->catalogue($user)[$key]);
    }

    /**
     * Group id => tile keys: the alerts, then every tile this person may have
     * whose page is in that sidebar group. Only the view changes, never the layout.
     *
     * @param  list<string>  $records
     * @return array<string, list<string>>
     */
    public function groupTiles(User $user, array $records = []): array
    {
        $groupOf = [];
        $groups = [];

        foreach (HomeGroups::for($user) as $group) {
            $groups[$group['id']] = array_values(array_filter(self::ALERTS, fn (string $key): bool => $this->allowed($user, $key)));

            foreach ($group['pages'] as $page) {
                $groupOf[$page['id']] ??= $group['id'];
            }
        }

        foreach ($this->catalogue($user) as $key => $tile) {
            $group = $tile['register'] !== null ? ($groupOf[$tile['register']] ?? null) : null;

            if ($group !== null && ! in_array($key, $groups[$group], true)) {
                $groups[$group][] = $key;
            }
        }

        return $groups;
    }

    /**
     * A button (an action or a page shortcut), not a card.
     */
    public function isApp(string $key): bool
    {
        return Shortcuts::isShortcut($key);
    }

    /**
     * The hub has no record cards (one person's profile section).
     */
    public function isRecord(string $key): bool
    {
        return false;
    }

    /**
     * The hub has no cards added from a page outside the catalogue.
     */
    public function isAddedCard(string $key): bool
    {
        return false;
    }

    /**
     * The hub has no item cards (one folder, file or centre).
     */
    public function isItem(string $key): bool
    {
        return false;
    }

    /**
     * A card of the catalogue (a panel or a page card), for some user.
     */
    public function isWidget(string $key): bool
    {
        return ! $this->isApp($key) && (in_array($key, self::HAND_MADE, true) || PageCards::isCard($key) || $this->panels->moduleComponentOf($key) !== null);
    }

    /**
     * The card's Livewire component: the module's own, the page card, or the
     * hand-made panel (desk.panels.<id>); null for a button.
     */
    public function component(string $key): ?string
    {
        if ($this->isApp($key)) {
            return null;
        }

        return $this->panels->moduleComponentOf($key) ?? (PageCards::isCard($key) ? 'desk.panels.page' : 'desk.panels.'.$key);
    }

    /**
     * What component() gives for a card: the panel the given component draws
     * (a page card or module card is told its key by componentParams()).
     */
    public static function keyOf(string $component): ?string
    {
        return str_starts_with($component, 'desk.panels.') && $component !== 'desk.panels.page' ? substr($component, strlen('desk.panels.')) : null;
    }

    /**
     * The extra parameters a card's component takes: a page card or a module
     * card is told which card it draws.
     *
     * @return array<string, mixed>
     */
    public function componentParams(string $key): array
    {
        return PageCards::isCard($key) || $this->panels->moduleComponentOf($key) !== null ? ['card' => $key] : [];
    }

    public function icon(string $key, ?User $user = null): string
    {
        if ($user !== null && ($tile = $this->catalogue($user)[$key] ?? null) !== null) {
            return $tile['icon'];
        }

        return $this->panels->iconOf($key);
    }

    /**
     * The tile's name, in the current language.
     */
    public function label(string $key, ?User $user = null): string
    {
        if ($user !== null && ($tile = $this->catalogue($user)[$key] ?? null) !== null) {
            return $tile['title'];
        }

        return $key;
    }

    /**
     * Any tile goes down to one cell: below `card` (the smallest size it can
     * show itself at) it is an icon that opens it in a side panel. `full` is
     * its usual size (the Desk's size and height). A button grows like any card.
     *
     * @return array{min: array{0: int, 1: int}, max: array{0: int, 1: int}, card: array{0: int, 1: int}, full?: array{0: int, 1: int}}
     */
    public function bounds(string $key): array
    {
        if ($this->isApp($key)) {
            return ['min' => [1, 1], 'max' => [Panels::MaxCols, Panels::MaxRows], 'card' => [3, 3]];
        }

        if (isset(self::SIZED[$key])) {
            return ['min' => self::SIZED[$key], 'max' => self::SIZED[$key], 'card' => self::SIZED[$key], 'full' => self::SIZED[$key]];
        }

        return [
            'min' => [1, 1],
            'max' => [Panels::MaxCols, Panels::MaxRows],
            'card' => self::CARD_SIZES[$key] ?? [Panels::MinCols, Panels::MinRows],
            'full' => $this->fullSize($key),
        ];
    }

    /**
     * The page a card opens on double-click (its register), when the person
     * may open it; null for a button (it is a link already) or a card without one.
     */
    public function page(User $user, string $key): ?string
    {
        $register = $this->isApp($key) ? null : ($this->catalogue($user)[$key]['register'] ?? null);

        return $register !== null && Route::has($register) && app(Destinations::class)->allows($user, $register) ? route($register) : null;
    }

    /**
     * A button has a card (it shows its page from `card` up).
     */
    public function hasCard(string $key): bool
    {
        return $this->isApp($key);
    }

    public function canResize(string $key): bool
    {
        return $this->bounds($key)['min'] !== $this->bounds($key)['max'];
    }

    /**
     * "CxR" kept inside the tile's bounds; anything unreadable becomes the default.
     */
    public function size(string $key, mixed $size): string
    {
        $bounds = $this->bounds($key);

        if (! is_string($size) || ! preg_match('/^(\d{1,2})x(\d{1,2})$/', $size, $m)) {
            return $this->defaultSize($key);
        }

        $cols = max($bounds['min'][0], min($bounds['max'][0], (int) $m[1]));
        $rows = max($bounds['min'][1], min($bounds['max'][1], (int) $m[2]));

        return $cols.'x'.$rows;
    }

    /**
     * A first home screen: DEFAULT_SCREEN, the same for every role, less what
     * the person may not see; then, hidden, everything else the person may add. A layout someone already saved keeps what it shows (clean()).
     *
     * @return list<array{key: string, size: string, pinned: bool, hidden: bool, style?: string}>
     */
    public function defaults(User $user): array
    {
        $available = $this->catalogue($user);
        $items = [];

        foreach (self::DEFAULT_SCREEN as $key => [$size, $fixed]) {
            if (! isset($available[$key])) {
                continue;
            }

            $items[$key] = [
                'key' => $key,
                'size' => $this->size($key, $size),
                'pinned' => false,
                'hidden' => false,
            ] + ($fixed ? ['fixed' => true] : $this->oneSize($key)) + $this->look($key, null);
        }

        foreach (array_keys($available) as $key) {
            $items[$key] ??= ['key' => $key, 'size' => $this->defaultSize($key), 'pinned' => false, 'hidden' => true] + $this->oneSize($key) + $this->look($key, null);
        }

        return array_slice(array_values($items), 0, self::MAX_ITEMS);
    }

    /**
     * The Desk's ready layouts this person is offered (Panels::readyLayoutsFor).
     *
     * @return array<string, list<string>> id => the tiles shown, in order
     */
    public function presets(User $user): array
    {
        $presets = [];

        foreach ($this->panels->readyLayoutsFor($user) as $ready) {
            $presets[$ready['key']] = array_values(array_column($ready['entries'], 'panel'));
        }

        return $presets;
    }

    /**
     * The whole layout for a preset: its tiles shown in its order at its
     * sizes, everything else hidden and still offered in Add. Null for one
     * this person is not offered.
     *
     * @return list<array{key: string, size: string, pinned: bool, hidden: bool, style?: string}>|null
     */
    public function presetLayout(User $user, string $id): ?array
    {
        $ready = collect($this->panels->readyLayoutsFor($user))->firstWhere('key', $id);

        if ($ready === null) {
            return null;
        }

        $all = array_column($this->defaults($user), null, 'key');
        $layout = [];

        foreach ($ready['entries'] as $entry) {
            if (isset($all[$entry['panel']])) {
                $layout[] = ['hidden' => false, 'size' => $this->size($entry['panel'], $entry['cols'].'x'.$entry['rows'])] + $all[$entry['panel']];
                unset($all[$entry['panel']]);
            }
        }

        foreach ($all as $item) {
            $layout[] = ['hidden' => true] + $item;
        }

        return $layout;
    }

    /**
     * Keep only known, allowed items with sizes inside their bounds, once each;
     * add any new item at the end (hidden if it is not shown by default);
     * pinned items first, keeping their relative order (each at its cell, `at`); at most MAX_ITEMS.
     *
     * @param  array<mixed>|null  $stored
     * @return list<array{key: string, size: string, pinned: bool, hidden: bool, style?: string, fixed?: bool, min?: bool, at?: array{0: int, 1: int}}>
     */
    public function clean(User $user, ?array $stored): array
    {
        if ($stored === null) {
            return $this->defaults($user);
        }

        $available = $this->catalogue($user);
        $out = [];

        foreach (array_slice($stored, 0, self::MAX_ITEMS * 2) as $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;

            if (! is_string($key) || isset($out[$key]) || ! isset($available[$key])) {
                continue;
            }

            $out[$key] = [
                'key' => $key,
                'size' => $this->size($key, $item['size'] ?? null),
                'pinned' => (bool) ($item['pinned'] ?? false),
                'hidden' => (bool) ($item['hidden'] ?? false),
            ]
                // Sized by hand, or one size only (SIZED): shown at exactly that size, never grown.
                + (! empty($item['fixed']) ? ['fixed' => true] : $this->oneSize($key))
                // Minimised only means something for a hidden tile.
                + (! empty($item['min']) && ! empty($item['hidden']) ? ['min' => true] : [])
                // At a cell: its place on the grid (x, y), for a shown tile (home-screen.js setCellsFrom).
                + (empty($item['hidden']) && ($at = $this->anchor($item['at'] ?? null)) !== null ? ['at' => $at] : [])
                + $this->look($key, $item['style'] ?? null);
        }

        $first = [];

        foreach ($this->defaults($user) as $item) {
            // Someone who never had the weather card or what may be waiting on them gets it first.
            if (! isset($out[$item['key']]) && in_array($item['key'], [...self::LEADS, ...self::ALERTS], true)) {
                $first[$item['key']] = $item;

                continue;
            }

            $out[$item['key']] ??= $item;
        }

        $out = array_values($first + $out);
        // Pinned first in the list (a pinned tile is placed by its cell when it has one, `at`).
        usort($out, fn (array $a, array $b): int => (int) $b['pinned'] <=> (int) $a['pinned']);

        return array_slice($out, 0, self::MAX_ITEMS);
    }

    public function defaultSize(string $key): string
    {
        [$cols, $rows] = $this->isApp($key) ? [1, 1] : $this->fullSize($key);

        return $cols.'x'.$rows;
    }

    /**
     * A card's usual size: its Desk size's columns, its Desk height.
     *
     * @return array{0: int, 1: int}
     */
    private function fullSize(string $key): array
    {
        $size = $this->deskSizes[$key] ?? (PageCards::isCard($key) ? 'L' : 'M');

        return [Panels::Sizes[$size] ?? Panels::Sizes['M'], max(Panels::MinRows, min(Panels::MaxRows, $this->panels->rowsOf($key)))];
    }

    /**
     * What this person may put on the home screen (Panels::availableTo),
     * noting each card's Desk size for its usual size (fullSize).
     *
     * @return array<string, array{id: string, title: string, description: string, icon: string, size: string, register: string|null, kind: 'panel'|'card'|'action'|'page'}>
     */
    private function catalogue(User $user): array
    {
        $available = $this->panels->availableTo($user);
        $this->deskSizes += array_column($available, 'size', 'id');

        return $available;
    }

    /**
     * A tile's cell: [column, row] from the top start corner, inside the
     * widest grid (12 columns) and a sane depth; anything else is dropped.
     *
     * @return array{0: int, 1: int}|null
     */
    private function anchor(mixed $at): ?array
    {
        if (! is_array($at) || count($at) !== 2 || ! array_is_list($at)) {
            return null;
        }

        [$x, $y] = $at;

        return is_int($x) && is_int($y) && $x >= 0 && $x < Panels::MaxCols && $y >= 0 && $y < 200 ? [$x, $y] : null;
    }

    /**
     * A tile with one size only (SIZED) is always `fixed`.
     *
     * @return array{fixed?: true}
     */
    private function oneSize(string $key): array
    {
        return isset(self::SIZED[$key]) ? ['fixed' => true] : [];
    }

    /**
     * @return array{style?: string}
     */
    private function look(string $key, mixed $style): array
    {
        if (! isset(self::LOOKS[$key])) {
            return [];
        }

        return ['style' => in_array($style, self::LOOKS[$key], true) ? $style : self::LOOKS[$key][0]];
    }
}
