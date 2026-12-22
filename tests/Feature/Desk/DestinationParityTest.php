<?php

use App\Models\Role;
use App\Support\Desk\Destinations;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/*
| A page the sidebar, the Ask bar and the Desk offer must open for that viewer:
| nobody is sent to "This area is outside your role" (403) by a link the app
| drew itself. Administrators get no shortcut: they see what their permissions
| open, like everyone else.
*/

test('every page offered to a role opens for it', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $destinations = app(Destinations::class);
    $broken = [];

    foreach (Role::query()->orderBy('name')->pluck('name') as $role) {
        $user = User::factory()->role($role)->create();

        foreach (array_column($destinations->for($user), 'route') as $route) {
            $definition = Route::getRoutes()->getByName($route);

            if ($definition === null || str_contains($definition->uri(), '{')) {
                continue;
            }

            if ($this->actingAs($user)->get(route($route))->getStatusCode() === 403) {
                $broken[] = "{$role}: {$route}";
            }
        }
    }

    expect($broken)->toBe([]);
});

test('an administrator whose role lacks a page\'s permission is not offered that page', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Role::findByName('Super Admin')->revokePermissionTo(['media-requests.work', 'media-requests.manage']);
    $admin = User::factory()->role('Super Admin')->create();

    expect(app(Destinations::class)->allows($admin, 'media-requests.board'))->toBeFalse()
        ->and(array_column(app(Destinations::class)->for($admin), 'route'))->not->toContain('media-requests.board');

    $this->actingAs($admin)->get(route('media-requests.board'))->assertForbidden();
});
