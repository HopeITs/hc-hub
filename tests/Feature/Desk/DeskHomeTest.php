<?php

use App\Support\Home\HomeLayout;
use Livewire\Livewire;
use Modules\Core\Models\User;

test('a home screen with every tile taken off draws no tile and still offers Add and the ready layouts', function () {
    $empty = User::factory()->role('Team Member')->create();
    $home = app(HomeLayout::class);
    $home->store($empty, array_map(fn (array $item): array => ['hidden' => true] + $item, $home->defaults($empty)));

    Livewire::actingAs($empty)->test('pages::desk.index')
        ->assertDontSeeHtml('class="hc-tile')
        ->assertSeeHtml('x-ref="add"')
        ->assertSeeHtml('data-testid="dashboard-presets"');

    Livewire::actingAs(User::factory()->role('Team Member')->create())->test('pages::desk.index')
        ->assertSeeHtml('class="hc-tile');
});
