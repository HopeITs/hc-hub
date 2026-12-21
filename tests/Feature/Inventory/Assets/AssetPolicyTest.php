<?php

use App\Models\AccessGrant;
use App\Models\Permission;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;

/*
| AssetPolicy (I04, contracts §4): a permission held by role works in the
| user's own city only, view-all lifts the limit for viewing, and an access
| grant on a city adds that city.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function assetPolicyUser(City $city, array $permissions = []): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

beforeEach(function () {
    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->homeAsset = Asset::factory()->forCity($this->home)->create();
    $this->awayAsset = Asset::factory()->forCity($this->away)->create();
});

test('an ability passes in the user\'s own city and fails in another', function (string $ability, string $permission) {
    $user = assetPolicyUser($this->home, [$permission]);

    expect($user->can($ability, $this->homeAsset))->toBeTrue()
        ->and($user->can($ability, $this->awayAsset))->toBeFalse();
})->with([
    'view' => ['view', 'inventory.view-city'],
    'update' => ['update', 'inventory.manage'],
    'assign' => ['assign', 'inventory.assign'],
    'return' => ['return', 'inventory.assign'],
    'transfer' => ['transfer', 'inventory.transfer'],
    'requestDisposal' => ['requestDisposal', 'inventory.dispose'],
    'report' => ['report', 'inventory.assign'],
]);

test('an ability fails without its permission, even in the user\'s own city', function (string $ability) {
    $user = assetPolicyUser($this->home, ['inventory.view-own']);

    expect($user->can($ability, $this->homeAsset))->toBeFalse();
})->with(['view', 'update', 'assign', 'return', 'transfer', 'requestDisposal', 'report']);

test('create needs manage in the chosen city, or somewhere when no city is given', function () {
    $manager = assetPolicyUser($this->home, ['inventory.manage']);
    $viewer = assetPolicyUser($this->home, ['inventory.view-city']);

    expect($manager->can('create', [Asset::class, $this->home->id]))->toBeTrue()
        ->and($manager->can('create', [Asset::class, $this->away->id]))->toBeFalse()
        ->and($manager->can('create', Asset::class))->toBeTrue()
        ->and($viewer->can('create', [Asset::class, $this->home->id]))->toBeFalse()
        ->and($viewer->can('create', Asset::class))->toBeFalse();
});

test('viewAny needs view-all or view-city, not view-own', function (array $permissions, bool $allowed) {
    expect(assetPolicyUser($this->home, $permissions)->can('viewAny', Asset::class))->toBe($allowed);
})->with([
    'view-all' => [['inventory.view-all'], true],
    'view-city' => [['inventory.view-city'], true],
    'view-own only' => [['inventory.view-own'], false],
    'nothing' => [[], false],
]);

test('view-all views an asset in any city but does not let its holder manage it', function () {
    $user = assetPolicyUser($this->home, ['inventory.view-all']);

    expect($user->can('view', $this->awayAsset))->toBeTrue()
        ->and($user->can('update', $this->awayAsset))->toBeFalse();
});

test('view-own views and reports only the asset the user\'s employee holds', function () {
    $user = assetPolicyUser($this->home, ['inventory.view-own']);
    $held = Asset::factory()->forCity($this->away)->inUse(Employee::query()->findOrFail($user->employee_id))->create();
    $other = Asset::factory()->forCity($this->home)->inUse()->create();

    expect($user->can('view', $held))->toBeTrue()
        ->and($user->can('report', $held))->toBeTrue()
        ->and($user->can('view', $other))->toBeFalse()
        ->and($user->can('report', $other))->toBeFalse()
        ->and($user->can('update', $held))->toBeFalse();
});

test('an access grant on a city adds that city', function () {
    config()->set('access-control.access_grants.enabled', true);
    $user = assetPolicyUser($this->home);
    AccessGrant::factory()->permission('inventory.manage')->on('city', $this->away->id)->create(['user_id' => $user->id]);
    AccessGrant::factory()->permission('inventory.view-city')->on('city', $this->away->id)->create(['user_id' => $user->id]);

    expect($user->can('update', $this->awayAsset))->toBeTrue()
        ->and($user->can('create', [Asset::class, $this->away->id]))->toBeTrue()
        ->and($user->can('viewAny', Asset::class))->toBeTrue()
        ->and($user->can('update', $this->homeAsset))->toBeFalse();
});
