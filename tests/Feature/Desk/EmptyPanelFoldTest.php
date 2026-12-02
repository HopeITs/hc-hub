<?php

use App\Support\Desk\Panels;
use Livewire\Livewire;
use Modules\Core\Models\User;

test('pin and collapse saved before they were removed are ignored: the desk loads in its saved order and the panel menu only removes', function () {
    $user = User::factory()->role('Team Member')->create();
    $layout = app(Panels::class)->layoutFor($user);
    $panel = $layout[1]['panel'];
    $user->forceFill(['desk_layout' => $layout, 'desk_panel_flags' => ['pinned' => [$panel], 'folded' => [$panel]]])->save();

    Livewire::withoutLazyLoading();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-desk-flags', false)
        ->assertDontSee('data-panel-pin', false)
        ->assertDontSee('data-panel-fold', false)
        ->assertDontSee('data-panel-unfold', false);

    expect(array_column(app(Panels::class)->layoutFor($user->fresh()), 'panel'))->toBe(array_column($layout, 'panel'));
});

test('saving the desk keeps the order it was given', function () {
    $user = User::factory()->role('Team Member')->create();
    $layout = app(Panels::class)->layoutFor($user);
    $user->forceFill(['desk_panel_flags' => ['pinned' => [end($layout)['panel']], 'folded' => []]])->save();
    $reordered = array_map(fn (array $entry): array => ['panel' => $entry['panel'], 'cols' => $entry['cols'], 'rows' => $entry['rows']], $layout);
    [$reordered[0], $reordered[1]] = [$reordered[1], $reordered[0]];

    Livewire::actingAs($user)->test('pages::desk.index')->call('arrangePanels', $reordered);

    expect(array_slice(array_column(app(Panels::class)->layoutFor($user->fresh()), 'panel'), 0, 2))->toBe([$layout[1]['panel'], $layout[0]['panel']]);
});

test('a panel with nothing to show is marked to fold itself', function () {
    $user = User::factory()->role('Super Admin')->create();

    Livewire::actingAs($user)->test('desk.panels.reviews', ['size' => 'L'])->assertSeeHtml('data-empty');
});

test('the to-do list folds itself while it is empty and stays open once it holds a to-do', function () {
    $user = User::factory()->role('Team Member')->create();

    Livewire::actingAs($user)->test('desk.panels.todo', ['size' => 'L'])
        ->assertSeeHtml('data-empty')
        ->call('add', 'Call the donor back')
        ->assertDontSeeHtml('data-empty');
});

test('the customize sheet can take every panel off the desk', function () {
    $user = User::factory()->role('Team Member')->create();

    Livewire::actingAs($user)->test('pages::desk.index')
        ->assertSeeHtml('data-customize-clear')
        ->call('saveLayout', []);

    expect($user->fresh()->desk_layout)->toBe([])
        ->and(app(Panels::class)->layoutFor($user->fresh()))->toBe([]);
});

test('ready layouts bring the page cards each job uses, and no buttons', function () {
    $user = User::factory()->role('Financial')->create();
    $money = collect(app(Panels::class)->readyLayoutsFor($user))->firstWhere('key', 'money');

    expect(array_column($money['entries'], 'panel'))->toContain('money', 'p-funding-agreements')
        ->not->toContain('a-transfer');
});
