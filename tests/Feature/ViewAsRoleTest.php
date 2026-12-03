<?php

use App\Support\Access\ViewAsRole;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

function viewAsRoleId(string $name): int
{
    return Role::findByName($name, 'web')->id;
}

test('viewing as one role narrows permissions to that role, and clearing restores them', function () {
    $user = User::factory()->role('Team Member')->role('General Manager')->create();

    $this->actingAs($user)->get(route('activity.index'))->assertOk();

    $this->actingAs($user)
        ->from(route('dashboard'))
        ->post(route('view-as-role.update'), ['role_id' => viewAsRoleId('Team Member')])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas(ViewAsRole::SessionKey, viewAsRoleId('Team Member'));

    $this->get(route('activity.index'))->assertForbidden();
    expect($user->can('activity-log.view'))->toBeFalse()
        ->and($user->getRoleNames()->all())->toBe(['Team Member']);

    $this->from(route('dashboard'))
        ->post(route('view-as-role.update'), ['role_id' => ''])
        ->assertRedirect(route('dashboard'))
        ->assertSessionMissing(ViewAsRole::SessionKey);

    $this->get(route('activity.index'))->assertOk();
    expect($user->can('activity-log.view'))->toBeTrue();
});

test('a Super Admin viewing as another role is no longer an administrator', function () {
    $user = User::factory()->role('Super Admin')->role('Team Member')->create();

    $this->actingAs($user)
        ->withSession([ViewAsRole::SessionKey => viewAsRoleId('Team Member')])
        ->get(route('dashboard'))
        ->assertOk();

    expect($user->isAdministrator())->toBeFalse();
});

test('a role the user does not hold is refused and changes nothing', function () {
    $user = User::factory()->role('Team Member')->role('General Manager')->create();

    $this->actingAs($user)
        ->post(route('view-as-role.update'), ['role_id' => viewAsRoleId('Financial')])
        ->assertSessionHasErrors('role_id')
        ->assertSessionMissing(ViewAsRole::SessionKey);

    $this->get(route('activity.index'))->assertOk();
});

test('a role taken away while viewing as it silently ends the switch', function () {
    $user = User::factory()->role('Team Member')->role('General Manager')->create();

    $this->actingAs($user)->withSession([ViewAsRole::SessionKey => viewAsRoleId('Team Member')]);
    $user->roles()->detach(viewAsRoleId('Team Member'));

    $this->get(route('activity.index'))
        ->assertOk()
        ->assertSessionMissing(ViewAsRole::SessionKey);
});

test('only someone with two roles or more sees the View as menu, and the banner shows while it is on', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-test="view-as-menu"', false);

    $user = User::factory()->role('Team Member')->role('General Manager')->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-test="view-as-menu"', false)
        ->assertSee('data-test="view-as-role-'.viewAsRoleId('General Manager').'"', false)
        ->assertDontSee('data-test="view-as-banner"', false);

    $this->withSession([ViewAsRole::SessionKey => viewAsRoleId('Team Member')])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-test="view-as-menu"', false)
        ->assertSee('data-test="view-as-banner"', false)
        ->assertSee(__('access.view-as.banner', ['role' => 'Team Member']));
});

test('two roles that mean the same thing are offered once and viewed together', function () {
    App\Models\Role::findOrCreate('super-admin', 'web');
    $user = User::factory()->role('Super Admin')->role('super-admin')->role('Team Member')->create();

    expect(ViewAsRole::options($user)->pluck('name')->all())->toBe(['Super Admin', 'Team Member']);

    $this->actingAs($user)
        ->withSession([ViewAsRole::SessionKey => viewAsRoleId('super-admin')])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-test="view-as-role-'.viewAsRoleId('super-admin').'"', false)
        ->assertSee(__('access.view-as.banner', ['role' => 'Super Admin']));

    expect($user->getRoleNames()->sort()->values()->all())->toBe(['Super Admin', 'super-admin'])
        ->and($user->isAdministrator())->toBeTrue()
        ->and(ViewAsRole::label(App\Models\Role::findOrCreate('general-manager', 'web')))->toBe('General Manager');
});
