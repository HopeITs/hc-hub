<?php

use App\Models\Permission;
use App\Models\Role;
use App\Policies\UserPolicy;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Support\Employees\HrAccess;
use Modules\Hr\Support\Settings\HrAccess as SettingsHrAccess;

/*
| Nobody widens their own reach through the user and role admin: HR staff
| without user-management rights never reach it, a user manager cannot touch
| their own access or hand out administrator or access-management rights, and
| a regional HR login cannot make itself national HR by naming a role it does
| not hold.
*/

beforeEach(function () {
    SettingsHrAccess::flush();

    $this->city = City::factory()->create();
    $this->regionalRole = Role::findOrCreate('HR-'.strtoupper($this->city->slug), 'web');
    $this->nationalRole = Role::findOrCreate('HR-'.City::NATIONAL_SLUG, 'web');

    $clerkRole = Role::findOrCreate('Access Clerk', 'web');
    $clerkRole->givePermissionTo(Permission::findOrCreate('access-management.manage-users', 'web'));

    $this->clerk = User::factory()->role('Access Clerk')->create()->fresh();
    $this->regionalHr = User::factory()->role($this->regionalRole->name)->create()->fresh();

    $this->page = fn (User $actor) => Livewire::actingAs($actor)->test('pages::admin.users');
});

test('HR staff without user-management rights cannot open the user admin', function () {
    $this->actingAs($this->regionalHr)
        ->get(route('admin.users.index'))
        ->assertForbidden();

    ($this->page)($this->regionalHr)->assertForbidden();
});

test('a user manager cannot change their own roles or permissions', function () {
    expect((new UserPolicy)->update($this->clerk, $this->clerk))->toBeFalse();

    ($this->page)($this->clerk)
        ->call('selectUser', $this->clerk->id)
        ->set('userRoleIds', [$this->clerk->roles->first()->id, $this->nationalRole->id])
        ->set('userPermissionIds', [Permission::findOrCreate('contracts.export', 'web')->id])
        ->call('saveUserAccess')
        ->assertForbidden();

    $clerk = $this->clerk->fresh();

    expect($clerk->hasRole($this->nationalRole))->toBeFalse()
        ->and($clerk->hasDirectPermission('contracts.export'))->toBeFalse();
});

test('a user manager cannot hand out an administrator or access-management role', function (Closure $role) {
    $role = $role();

    ($this->page)($this->clerk)
        ->call('selectUser', $this->regionalHr->id)
        ->set('userRoleIds', [$this->regionalRole->id, $role->id])
        ->call('saveUserAccess')
        ->assertForbidden();

    expect($this->regionalHr->fresh()->hasRole($role))->toBeFalse();
})->with([
    'super admin' => fn () => Role::findOrCreate('Super Admin', 'web'),
    'a role carrying user management' => fn () => tap(Role::findOrCreate('Access Auditors', 'web'))
        ->givePermissionTo(Permission::findOrCreate('access-management.manage-roles', 'web')),
]);

test('a user manager cannot grant an access-management permission directly', function () {
    ($this->page)($this->clerk)
        ->call('selectUser', $this->regionalHr->id)
        ->set('userPermissionIds', [Permission::findOrCreate('access-management.manage-permissions', 'web')->id])
        ->call('saveUserAccess')
        ->assertForbidden();

    expect($this->regionalHr->fresh()->hasDirectPermission('access-management.manage-permissions'))->toBeFalse();
});

test('a user manager can give a role whose permissions they hold', function () {
    $readers = Role::findOrCreate('Contract Readers', 'web');
    $readers->givePermissionTo(Permission::findOrCreate('contracts.view', 'web'));
    $this->clerk->givePermissionTo('contracts.view');

    ($this->page)($this->clerk->fresh())
        ->call('selectUser', $this->regionalHr->id)
        ->set('userRoleIds', [$this->regionalRole->id, $readers->id])
        ->call('saveUserAccess')
        ->assertHasNoErrors();

    expect($this->regionalHr->fresh()->hasRole('Contract Readers'))->toBeTrue();
});

test('a user manager cannot give a role carrying a permission they lack', function () {
    $exporters = Role::findOrCreate('Contract Exporters', 'web');
    $exporters->givePermissionTo(Permission::findOrCreate('contracts.view', 'web'), Permission::findOrCreate('contracts.export', 'web'));
    $this->clerk->givePermissionTo('contracts.view');

    ($this->page)($this->clerk->fresh())
        ->call('selectUser', $this->regionalHr->id)
        ->set('userRoleIds', [$this->regionalRole->id, $exporters->id])
        ->call('saveUserAccess')
        ->assertForbidden();

    expect($this->regionalHr->fresh()->hasRole('Contract Exporters'))->toBeFalse();
});

test('a user manager grants directly only a permission they hold', function () {
    $view = Permission::findOrCreate('contracts.view', 'web');
    $export = Permission::findOrCreate('contracts.export', 'web');
    $this->clerk->givePermissionTo($view);

    ($this->page)($this->clerk->fresh())
        ->call('selectUser', $this->regionalHr->id)
        ->set('userPermissionIds', [$export->id])
        ->call('saveUserAccess')
        ->assertForbidden();

    expect($this->regionalHr->fresh()->hasDirectPermission('contracts.export'))->toBeFalse();

    ($this->page)($this->clerk->fresh())
        ->call('selectUser', $this->regionalHr->id)
        ->set('userPermissionIds', [$view->id])
        ->call('saveUserAccess')
        ->assertHasNoErrors();

    expect($this->regionalHr->fresh()->hasDirectPermission('contracts.view'))->toBeTrue();
});

test('a user manager cannot widen another user into national HR', function () {
    ($this->page)($this->clerk)
        ->call('selectUser', $this->regionalHr->id)
        ->set('userRoleIds', [$this->regionalRole->id, $this->nationalRole->id])
        ->set('userActiveRoleId', $this->nationalRole->id)
        ->call('saveUserAccess')
        ->assertForbidden();

    expect($this->regionalHr->fresh()->hasRole($this->nationalRole))->toBeFalse();
});

test('a regional HR login cannot switch to a role it does not hold', function () {
    $this->regionalHr->setActiveRole($this->nationalRole->id);

    $user = $this->regionalHr->fresh();

    expect($user->active_role_id)->not->toBe($this->nationalRole->id)
        ->and(HrAccess::cityIds($user))->toBe([$this->city->id]);
});

test('the admin refuses an active role outside the assigned roles', function () {
    ($this->page)(userWithRole('Super Admin'))
        ->call('selectUser', $this->regionalHr->id)
        ->set('userActiveRoleId', $this->nationalRole->id)
        ->call('saveUserAccess')
        ->assertHasErrors('userActiveRoleId');

    expect($this->regionalHr->fresh()->active_role_id)->not->toBe($this->nationalRole->id);
});

test('a super admin can make a user national HR', function () {
    ($this->page)(userWithRole('Super Admin'))
        ->call('selectUser', $this->regionalHr->id)
        ->set('userRoleIds', [$this->nationalRole->id])
        ->call('saveUserAccess')
        ->assertHasNoErrors();

    SettingsHrAccess::flush();

    expect(HrAccess::cityIds($this->regionalHr->fresh()))->toBeNull();
});
