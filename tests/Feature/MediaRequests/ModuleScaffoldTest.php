<?php

use App\Support\Desk\Destinations;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Permission;

/*
| The Media Requests module shell (M01): one empty page behind
| media-requests.view-own, reached from the Workspace group of the side nav.
*/

function mediaRequestsUser(bool $permitted = true): User
{
    $user = User::factory()->create();

    if ($permitted) {
        $user->givePermissionTo(Permission::findOrCreate('media-requests.view-own', 'web'));
    }

    return $user->fresh();
}

test('a permitted user opens the empty page', function () {
    $this->actingAs(mediaRequestsUser())
        ->get(route('media-requests.index'))
        ->assertOk()
        ->assertSee(__('media_requests.title'))
        ->assertSee(__('media_requests.empty.heading'));
});

test('the page reads in Arabic', function () {
    app()->setLocale('ar');

    $this->actingAs(mediaRequestsUser())
        ->get(route('media-requests.index'))
        ->assertOk()
        ->assertSee('طلبات الميديا');
});

test('a user without the permission gets 403', function () {
    $this->actingAs(mediaRequestsUser(permitted: false))
        ->get(route('media-requests.index'))
        ->assertForbidden();
});

test('a guest is sent to login', function () {
    $this->get(route('media-requests.index'))->assertRedirect(route('login'));
});

test('the side navigation offers the page only to a permitted user', function () {
    $routes = fn (User $user): array => collect(app(Destinations::class)->sidebarFor($user))
        ->flatMap(fn (array $group): array => array_column($group['items'], 'route'))
        ->all();

    expect($routes(mediaRequestsUser()))->toContain('media-requests.index')
        ->and($routes(mediaRequestsUser(permitted: false)))->not->toContain('media-requests.index');
});
