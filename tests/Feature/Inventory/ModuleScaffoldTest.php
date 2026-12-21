<?php

use App\Support\Desk\Destinations;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Permission;

/*
| The Inventory module shell (I01): one page behind inventory.view-own,
| reached from the Workspace group of the side nav. Since I18 the page is the
| overview for whoever may list assets; a holder is sent to My equipment.
*/

function inventoryUser(bool $permitted = true, bool $operator = false): User
{
    $user = User::factory()->create();

    if ($permitted) {
        $user->givePermissionTo(Permission::findOrCreate('inventory.view-own', 'web'));
    }

    if ($operator) {
        $user->givePermissionTo(Permission::findOrCreate('inventory.view-city', 'web'));
    }

    return $user->fresh();
}

test('a user who may list assets opens the page', function () {
    $this->actingAs(inventoryUser(operator: true))
        ->get(route('inventory.overview'))
        ->assertOk()
        ->assertSee(__('inventory.title'));
});

test('a user who only holds devices is sent to My equipment', function () {
    $this->actingAs(inventoryUser())
        ->get(route('inventory.overview'))
        ->assertRedirect(route('inventory.mine'));
});

test('the page reads in Arabic', function () {
    app()->setLocale('ar');

    $this->actingAs(inventoryUser(operator: true))
        ->get(route('inventory.overview'))
        ->assertOk()
        ->assertSee('المخزون');
});

test('a user without the permission gets 403', function () {
    $this->actingAs(inventoryUser(permitted: false))
        ->get(route('inventory.overview'))
        ->assertForbidden();
});

test('a guest is sent to login', function () {
    $this->get(route('inventory.overview'))->assertRedirect(route('login'));
});

test('the side navigation offers the page only to a permitted user', function () {
    $routes = fn (User $user): array => collect(app(Destinations::class)->sidebarFor($user))
        ->flatMap(fn (array $group): array => array_column($group['items'], 'route'))
        ->all();

    expect($routes(inventoryUser()))->toContain('inventory.overview')
        ->and($routes(inventoryUser(permitted: false)))->not->toContain('inventory.overview');
});
