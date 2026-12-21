<?php

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Home\HomeLayout;
use Livewire\Livewire;

/**
 * The home page (pages::desk.index) as hc-hr's home screen: the grid it draws
 * from the person's layout, every card a lazy tile, and nothing at all for a
 * tile that is hidden or not theirs. The browser side (drag, resize, pin, dock,
 * pop-out) is resources/js/home/home-screen.js and is not exercised here.
 */
if (! function_exists('drawnHomeTiles')) {
    /**
     * The tiles the page drew, in order.
     *
     * @return list<string>
     */
    function drawnHomeTiles(string $html): array
    {
        preg_match_all('/<div class="hc-tile[^"]*"[^>]*\sdata-key="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    /**
     * The home screen's data-home attribute (layout, absent tiles, editing…).
     *
     * @return array<string, mixed>
     */
    function homeScreenConfig(string $html): array
    {
        preg_match('/data-home="([^"]*)"/', $html, $match);

        return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
    }

    /**
     * @return array{key: string, size: string, pinned: bool, hidden: bool}
     */
    function homeScreenItem(string $key, string $size = '6x4', bool $hidden = false): array
    {
        return ['key' => $key, 'size' => $size, 'pinned' => false, 'hidden' => $hidden];
    }
}

test('a first visit draws the role\'s default layout, each card a lazy tile', function () {
    $user = userWithRole('Team Member');
    $shown = array_column(array_filter(app(HomeLayout::class)->defaults($user), fn (array $item): bool => ! $item['hidden']), 'key');

    $html = Livewire::actingAs($user)->test('pages::desk.index')->html();

    expect(drawnHomeTiles($html))->toBe($shown)
        // Buttons with a card (g-…) are drawn at once; only the widgets wait to load.
        ->and(substr_count($html, 'data-state="loading"'))->toBeGreaterThanOrEqual(count(array_filter($shown, fn (string $key): bool => ! app(HomeLayout::class)->hasCard($key))))
        ->and($html)->toContain('x-data="hcHomeScreen"')
        ->and($html)->not->toContain('data-desk-grid');
});

test('every hub role\'s home screen draws each of its cards inside its tile', function (string $role) {
    $html = Livewire::actingAs(userWithRole($role))->withoutLazyLoading()->test('pages::desk.index')->assertOk()->html();

    // In a tile, a panel drops its own grid cell: no resize edges and no Remove menu of the old Desk.
    expect($html)->toContain('dk-in-tile')
        ->and($html)->not->toContain('class="dk-rz')
        ->and($html)->not->toMatch('/\sdata-cols="/');
})->with(['General Manager', 'Public Relations Manager', 'Public Relations', 'MEAL', 'Financial', 'Managers', 'Media Team', 'Team Member']);

test('a hidden tile is not drawn and its card never loads, but Add still offers it', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    Livewire::test('pages::desk.index')->call('saveLayout', [homeScreenItem('tasks', hidden: true), homeScreenItem('needs')]);

    $html = Livewire::withoutLazyLoading()->test('pages::desk.index')->html();
    $tasks = collect(homeScreenConfig($html)['layout'])->firstWhere('key', 'tasks');

    expect(drawnHomeTiles($html))->not->toContain('tasks')
        ->and($html)->not->toContain('data-panel="tasks"')
        ->and($tasks['hidden'])->toBeTrue()
        ->and($html)->toContain("add('tasks')");
});

test('add draws a tile the page never had', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    Livewire::test('pages::desk.index')->call('saveLayout', [homeScreenItem('tasks', hidden: true)]);

    $page = Livewire::test('pages::desk.index');
    expect(drawnHomeTiles($page->html()))->not->toContain('tasks');

    $page->call('addTile', [homeScreenItem('tasks')])->assertHasNoErrors();

    expect($page->effects)->toHaveKey('html')
        ->and(drawnHomeTiles($page->html()))->toContain('tasks')
        ->and(collect(SavedHomeLayout::query()->sole()->layout)->firstWhere('key', 'tasks')['hidden'])->toBeFalse();
});

test('add cannot draw a tile the role may not have', function () {
    $this->actingAs(userWithRole('Team Member'));

    $page = Livewire::test('pages::desk.index')->call('addTile', [homeScreenItem('money'), homeScreenItem('nonsense', '1x1')]);

    expect(drawnHomeTiles($page->html()))->not->toContain('money')
        ->and(drawnHomeTiles($page->html()))->not->toContain('nonsense')
        ->and($page->html())->not->toContain('data-panel="money"');
});

test('customise in the address opens edit mode', function () {
    $this->actingAs(userWithRole('Team Member'));

    expect(homeScreenConfig($this->get(route('dashboard', ['customise' => 1]))->assertOk()->getContent())['editing'])->toBeTrue()
        ->and(homeScreenConfig($this->get(route('dashboard'))->assertOk()->getContent())['editing'])->toBeFalse();
});

test('the page loads its own script and offers presets, reset and the strip', function () {
    $html = $this->actingAs(userWithRole('Team Member'))->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toMatch('/<script type="module" src="[^"]*home-screen[^"]*\.js"/')
        ->and($html)->toContain('data-testid="dashboard-presets"')
        ->and($html)->toContain('data-testid="dashboard-reset-layout"')
        ->and($html)->toContain('data-testid="dashboard-reset-all"')
        ->and($html)->toContain('data-testid="dashboard-dock"')
        ->and($html)->toContain('x-ref="customise"');
});

test('the preset the screen matches is pressed', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    $preset = array_key_first(app(HomeLayout::class)->presets($user));

    $html = Livewire::test('pages::desk.index')->call('applyPreset', $preset)->html();

    expect($html)->toMatch('/data-preset="'.preg_quote($preset, '/').'"[^>]*aria-pressed="true"/');
});
