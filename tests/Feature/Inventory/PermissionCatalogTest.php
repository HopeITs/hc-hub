<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Modules\Core\Models\User;

/*
| The inventory permission group and what each built-in role holds (I02,
| contracts §4).
*/

const INVENTORY_ACTIONS = [
    'view-own', 'view-city', 'view-all', 'manage', 'assign', 'transfer', 'dispose',
    'approve-disposal', 'audit', 'sims.manage', 'licenses.manage', 'import',
];

/**
 * @return list<string>
 */
function inventoryPermissionsOf(string $role): array
{
    return Role::findByName($role, 'web')->permissions
        ->pluck('name')
        ->filter(fn (string $name): bool => str_starts_with($name, 'inventory.'))
        ->map(fn (string $name): string => substr($name, strlen('inventory.')))
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function inventoryHoldersOf(string $action): array
{
    return Role::query()
        ->whereHas('permissions', fn ($query) => $query->where('name', "inventory.{$action}"))
        ->orderBy('name')
        ->pluck('name')
        ->all();
}

test('the catalog lists every inventory action in contract order and sync creates them', function () {
    expect(config('access-control.groups.inventory'))->toBe(INVENTORY_ACTIONS);

    Artisan::call('permissions:sync');

    foreach (INVENTORY_ACTIONS as $action) {
        expect(Permission::query()->where('name', "inventory.{$action}")->exists())->toBeTrue();
    }

    expect(Permission::query()->where('name', 'like', 'inventory.%')->count())->toBe(12);
});

test('each role holds exactly its inventory baseline', function (string $role, array $actions) {
    Artisan::call('permissions:sync');

    expect(inventoryPermissionsOf($role))->toEqualCanonicalizing($actions);
})->with([
    'Team Member' => ['Team Member', ['view-own']],
    'Media Team' => ['Media Team', ['view-own']],
    'Media Manager' => ['Media Manager', ['view-own']],
    'Public Relations' => ['Public Relations', ['view-own']],
    'Public Relations Manager' => ['Public Relations Manager', ['view-own']],
    'MEAL' => ['MEAL', ['view-own']],
    'Financial' => ['Financial', ['view-own']],
    'Managers' => ['Managers', ['view-own']],
    'General Manager' => ['General Manager', ['view-own', 'view-all', 'approve-disposal']],
    'Super Admin' => ['Super Admin', INVENTORY_ACTIONS],
]);

test('only the General Manager and Super Admin approve a disposal, and only Super Admin operates the register', function () {
    Artisan::call('permissions:sync');

    expect(inventoryHoldersOf('approve-disposal'))->toBe(['General Manager', 'Super Admin']);

    foreach (['dispose', 'manage', 'assign', 'transfer', 'audit', 'view-city', 'sims.manage', 'licenses.manage', 'import'] as $action) {
        expect(inventoryHoldersOf($action))->toBe(['Super Admin']);
    }

    // Requesting and approving a disposal meet in one role only.
    expect(array_intersect(inventoryHoldersOf('dispose'), inventoryHoldersOf('approve-disposal')))->toBe(['Super Admin']);
});

test('a second sync changes nothing', function () {
    Artisan::call('permissions:sync');
    Artisan::call('permissions:sync');

    expect(Artisan::output())->toContain('Permissions are already up to date.');
});

test('the roles tab names the three manage keys apart', function () {
    Artisan::call('permissions:sync');

    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $admin->setActiveRole(Role::query()->where('name', 'Super Admin')->sole()->id);

    Livewire::actingAs($admin)
        ->test('pages::admin.users')
        ->call('showTab', 'roles')
        ->call('selectRole', Role::query()->where('name', 'Super Admin')->sole()->id)
        ->assertSeeText('Manage SIM lines')
        ->assertSeeText('Manage licences');
});
