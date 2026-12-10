<?php

use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Livewire\Livewire;
use Modules\Core\Models\User;

test('pin and collapse saved on the old desk are ignored: the home screen draws no old panel menu', function () {
    $user = User::factory()->role('Team Member')->create();
    $panel = app(HomeLayout::class)->shown($user)[0];
    $user->forceFill(['desk_panel_flags' => ['pinned' => [$panel], 'folded' => [$panel]]])->save();

    Livewire::withoutLazyLoading();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-key="'.$panel.'"', false)
        ->assertDontSee('data-desk-flags', false)
        ->assertDontSee('data-panel-pin', false)
        ->assertDontSee('data-panel-fold', false)
        ->assertDontSee('data-panel-unfold', false);
});

test('a tile with nothing to show is marked empty, for the home screen to fold', function () {
    $user = User::factory()->role('Super Admin')->create();

    Livewire::actingAs($user)->test('desk.panels.reviews', ['size' => 'L', 'inTile' => true])->assertSeeHtml('data-tile-empty');
});

test('the to-do list folds itself while it is empty and stays open once it holds a to-do', function () {
    $user = User::factory()->role('Team Member')->create();

    Livewire::actingAs($user)->test('desk.panels.todo', ['size' => 'L', 'inTile' => true])
        ->assertSeeHtml('data-tile-empty')
        ->call('add', 'Call the donor back')
        ->assertDontSeeHtml('data-tile-empty');
});

test('ready layouts bring the page cards each job uses, and no buttons', function () {
    $user = User::factory()->role('Financial')->create();
    $money = collect(app(Panels::class)->readyLayoutsFor($user))->firstWhere('key', 'money');

    expect(array_column($money['entries'], 'panel'))->toContain('money', 'p-funding-agreements')
        ->not->toContain('a-transfer');
});
