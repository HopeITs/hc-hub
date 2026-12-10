<?php

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Desk\Shortcuts;
use Illuminate\Support\Arr;
use Livewire\Livewire;

/**
 * What the home screen keeps for hc-hr's tile behaviours: a tile placed by
 * hand stays put, a minimised one waits in the dock, and every tile carries
 * the window controls, grips and words home-screen.js reads.
 */
test('a tile placed by hand stays put, and a minimised tile is kept for the dock only while hidden', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);

    Livewire::test('pages::desk.index')->call('saveLayout', [
        ['key' => 'needs', 'size' => '6x4', 'pinned' => false, 'hidden' => false, 'fixed' => true, 'at' => [0, 0]],
        ['key' => 'tasks', 'size' => '6x4', 'pinned' => false, 'hidden' => true, 'min' => true],
        ['key' => 'coming', 'size' => '6x4', 'pinned' => false, 'hidden' => false, 'min' => true],
    ])->assertHasNoErrors();

    $saved = collect(SavedHomeLayout::query()->sole()->layout)->keyBy('key');

    expect($saved['needs']['fixed'])->toBeTrue()
        ->and([$saved['tasks']['hidden'], $saved['tasks']['min']])->toBe([true, true])
        ->and($saved['coming'])->not->toHaveKey('min');
});

test('a minimised card is not drawn on the grid and the dock is there to restore it', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    Livewire::test('pages::desk.index')->call('saveLayout', [
        ['key' => 'needs', 'size' => '6x4', 'pinned' => false, 'hidden' => false],
        ['key' => 'tasks', 'size' => '6x4', 'pinned' => false, 'hidden' => true, 'min' => true],
    ]);

    $html = Livewire::withoutLazyLoading()->test('pages::desk.index')->html();
    preg_match_all('/<div class="hc-tile[^"]*"[^>]*\sdata-key="([^"]+)"/', $html, $drawn);

    expect($drawn[1])->toContain('needs')
        ->and($drawn[1])->not->toContain('tasks')
        ->and($html)->toContain('data-testid="dashboard-dock"');
});

test('every card tile has its window controls, its grips and a popover body', function () {
    $html = $this->actingAs(userWithRole('Team Member'))->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toContain('class="hc-wmini"')
        ->and($html)->toContain('class="hc-tile-line"')
        ->and($html)->toContain('hc-t-pin')
        ->and($html)->toContain('minimise(')
        ->and($html)->toContain('maximise(')
        ->and($html)->toContain('class="hc-grip" data-corner="end-end"')
        ->and($html)->toContain('class="hc-grip hc-grip-more" data-corner="start-start" aria-hidden="true"')
        ->and($html)->toContain('id="hc-panel-needs" popover="manual"');
});

test('a button tile is drawn as an app card that opens its page', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    $app = collect(app(Shortcuts::class)->for($user))->first(fn (array $shortcut): bool => $shortcut['kind'] === 'page') ?? collect(app(Shortcuts::class)->for($user))->first();

    $html = Livewire::test('pages::desk.index')
        ->call('addTile', [['key' => $app['id'], 'size' => '3x3', 'pinned' => false, 'hidden' => false]])
        ->html();

    expect($html)->toContain('class="hc-appcard"')
        ->and($html)->toContain('href="'.$app['href'].'"');
});

test('the home screen\'s words are there in English and Arabic', function () {
    $english = require lang_path('en/home.php');
    $arabic = require lang_path('ar/home.php');

    expect(array_keys(Arr::dot($arabic)))->toEqualCanonicalizing(array_keys(Arr::dot($english)))
        ->and(Arr::dot($english))->toHaveKeys(['customise', 'reset_menu.layout', 'hub.label', 'window.out', 'minimise', 'maximise']);
});
