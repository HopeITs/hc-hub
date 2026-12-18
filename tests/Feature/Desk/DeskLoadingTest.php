<?php

use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use App\Support\Home\HomeLayout;
use Livewire\Livewire;
use Modules\Core\Models\User;

/*
| The Desk paints at once: every panel on the grid is mounted with `defer.bundle`
| and shows a titled placeholder on its own grid cells until its data arrives,
| all panels in one request (home-screen.js asks for each alone if that fails,
| and desk-load.js shows Retry on the one that fails again).
*/

test('the desk page draws its panels as placeholders and leaves their data for later', function () {
    $user = User::factory()->role('General Manager')->create();
    app(HomeLayout::class)->store($user, [['key' => 'needs']]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('wire:name="desk.panels.needs"', false)
        ->assertSee('data-desk-pending', false)
        ->assertSee('$wire.__lazyLoad(', false)
        ->assertSee(__('desk.panel.needs.title'))
        ->assertDontSee('data-health=', false);
});

test('a placeholder sits on the same grid cells as its panel and offers Retry, hidden until a load fails', function () {
    $user = User::factory()->role('Super Admin')->create();
    $size = ['size' => 'L', 'gridCols' => 5, 'gridRows' => 3, 'index' => 2, 'total' => 4];

    Livewire::actingAs($user)
        ->test('desk.panels.needs', ['lazy' => true, ...$size])
        ->assertSeeHtml('id="dk-panel-needs" style="--span:5;--rows:3;--i:2;--narrow:var(--narrow-needs)" data-cols="5" data-rows="3" data-idx="2"  data-panel="needs" data-desk-pending')
        ->assertSeeHtml('role="alert" hidden data-desk-failed')
        ->assertSeeHtml('data-desk-retry');

    Livewire::actingAs($user)
        ->test('desk.panels.needs', $size)
        ->assertSeeHtml('style="--span:5;--rows:3;--i:2;--narrow:var(--narrow-needs)" data-cols="5" data-rows="3" data-idx="2"  data-panel="needs"')
        ->assertDontSeeHtml('data-desk-pending');
});

test('a page card placeholder is titled with its page', function () {
    $card = PageCards::idFor('strategies.index');

    Livewire::actingAs(User::factory()->role('Super Admin')->create())
        ->test('desk.panels.page', ['defer' => true, 'card' => $card, 'size' => 'L'])
        ->assertSeeHtml('id="dk-panel-'.$card.'"')
        ->assertSee(app(Destinations::class)->find('strategies.index')['label']);
});

test('every card asks for its content with the others, so the grid settles once', function () {
    $user = User::factory()->role('General Manager')->create();
    app(HomeLayout::class)->store($user, [['key' => 'needs'], ['key' => 'overdue'], ['key' => 'tasks']]);

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    $loading = collect($found[1])
        ->map(fn (string $snapshot): array => json_decode(html_entity_decode($snapshot, ENT_QUOTES), true)['memo'])
        ->filter(fn (array $memo): bool => ($memo['lazyLoaded'] ?? null) === false)
        ->pluck('lazyIsolated', 'name');

    expect($loading)->toHaveKeys(['desk.late-alert', 'desk.panels.needs', 'desk.panels.overdue', 'desk.panels.tasks'])
        ->and($loading->only(['desk.late-alert', 'desk.panels.needs', 'desk.panels.overdue', 'desk.panels.tasks'])->filter())->toBeEmpty();
});
