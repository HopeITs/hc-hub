<?php

use App\Models\Permission;
use App\Models\Role;
use Livewire\Livewire;

/*
| hc-hr's person-only permissions (access-control.never_granted_to_roles): given
| to one named person from the Users tab of admin/users, never to a role.
*/

beforeEach(function () {
    $this->superAdmin = userWithRole('Super Admin');
    $this->erasure = Permission::findByName('recruitment-applicants.request-erasure', 'web');
    $this->meal = Role::findByName('MEAL', 'web');
});

test('no role holds a person-only permission on a fresh database', function () {
    $holders = Role::query()
        ->whereHas('permissions', fn ($query) => $query->whereIn('name', config('access-control.never_granted_to_roles')))
        ->pluck('name')
        ->all();

    expect($holders)->toBe([]);
});

test('the roles tab neither lists nor saves a person-only permission', function () {
    $component = Livewire::actingAs($this->superAdmin)
        ->test('pages::admin.users')
        ->call('showTab', 'roles')
        ->call('selectRole', $this->meal->id)
        ->assertDontSeeHtml('wire:key="role-permission-'.$this->erasure->id.'"');

    $component->call('selectAllRolePermissions');
    expect($component->get('rolePermissionIds'))->not->toContain($this->erasure->id);

    $component->set('rolePermissionIds', [...$component->get('rolePermissionIds'), $this->erasure->id])
        ->call('saveRolePermissions')
        ->assertHasNoErrors();

    expect($this->meal->fresh()->hasPermissionTo($this->erasure))->toBeFalse();
});

test('a person-only permission is granted to one person from the users tab', function () {
    $person = userWithRole('MEAL');

    Livewire::actingAs($this->superAdmin)
        ->test('pages::admin.users')
        ->call('selectUser', $person->id)
        ->set('userPermissionIds', [$this->erasure->id])
        ->call('saveUserAccess')
        ->assertHasNoErrors();

    expect($person->fresh()->hasDirectPermission($this->erasure))->toBeTrue()
        ->and($this->meal->fresh()->hasPermissionTo($this->erasure))->toBeFalse();
});

test('the migration takes person-only permissions off roles and keeps direct grants', function () {
    $person = userWithRole('MEAL');
    $person->givePermissionTo($this->erasure);
    Role::findByName('Super Admin', 'web')->givePermissionTo(config('access-control.never_granted_to_roles'));

    (require glob(database_path('migrations/*_take_person_only_permissions_off_roles.php'))[0])->up();

    expect(Role::findByName('Super Admin', 'web')->permissions()->whereIn('name', config('access-control.never_granted_to_roles'))->exists())->toBeFalse()
        ->and($person->fresh()->hasDirectPermission($this->erasure))->toBeTrue();
});
