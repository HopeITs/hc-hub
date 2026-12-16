<?php

use App\Models\AccessGrant;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\AssetAccess;

/*
| Who sees which asset (I04, contracts §3): Asset::visibleTo() is the one
| definition. view-all sees everything, view-city the user's own city plus the
| cities granted to them, view-own what their employee holds, nobody else
| anything.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function assetViewer(?City $city, array $permissions = []): User
{
    $employee = Employee::factory()->create(['city_id' => $city?->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

/**
 * @return list<int>
 */
function visibleAssetIds(User $user): array
{
    return Asset::query()->visibleTo($user)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
}

beforeEach(function () {
    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->homeAsset = Asset::factory()->forCity($this->home)->create();
    $this->awayAsset = Asset::factory()->forCity($this->away)->create();
});

test('view-all sees every asset in every city', function () {
    $user = assetViewer($this->home, ['inventory.view-all']);

    expect(visibleAssetIds($user))->toBe([$this->homeAsset->id, $this->awayAsset->id]);
});

test('view-city held by role sees the user\'s own city and not another', function () {
    $user = assetViewer($this->home, ['inventory.view-city']);

    expect(visibleAssetIds($user))->toBe([$this->homeAsset->id]);
});

test('view-city given by an access grant on a city sees that city', function () {
    config()->set('access-control.access_grants.enabled', true);
    $user = assetViewer($this->home);
    AccessGrant::factory()->permission('inventory.view-city')->on('city', $this->away->id)->create(['user_id' => $user->id]);

    expect(visibleAssetIds($user))->toBe([$this->awayAsset->id]);
});

test('a grant gives nothing while access grants are switched off', function () {
    $user = assetViewer($this->home);
    AccessGrant::factory()->permission('inventory.view-city')->on('city', $this->away->id)->create(['user_id' => $user->id]);

    expect(visibleAssetIds($user))->toBe([]);
});

test('view-own sees only what the user\'s employee holds', function () {
    $user = assetViewer($this->home, ['inventory.view-own']);
    $held = Asset::factory()->forCity($this->away)->inUse(Employee::query()->findOrFail($user->employee_id))->create();
    Asset::factory()->forCity($this->home)->inUse()->create();

    expect(visibleAssetIds($user))->toBe([$held->id]);
});

test('a user with no inventory permission sees nothing', function () {
    $user = assetViewer($this->home);
    Asset::factory()->forCity($this->home)->inUse(Employee::query()->findOrFail($user->employee_id))->create();

    expect(visibleAssetIds($user))->toBe([]);
});

test('the scope is one query however many assets there are', function () {
    $user = assetViewer($this->home, ['inventory.view-city', 'inventory.view-own']);
    app(AssetAccess::class)->cityIds($user, 'inventory.view-city');

    $count = function () use ($user): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Asset::query()->visibleTo($user)->get();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $few = $count();
    Asset::factory()->count(10)->forCity($this->home)->create();
    $many = $count();

    expect(visibleAssetIds($user))->toHaveCount(11)
        ->and($few)->toBe(1)
        ->and($many)->toBe(1);
});
