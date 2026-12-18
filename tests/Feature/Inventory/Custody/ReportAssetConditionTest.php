<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| ReportAssetCondition (I07, contracts §5, D7): an asset is reported broken
| or missing, or put back in service; a held asset keeps its open custody,
| and putting it back returns it to its holder. The holder may report a
| problem but only IT of the city may put an asset back.
*/

/**
 * @param  list<string>  $permissions
 */
function reportTestUser(City $city, array $permissions, ?Employee $employee = null): User
{
    return Activity::withoutRecording(function () use ($city, $permissions, $employee): User {
        $employee ??= Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

function reportTestAsset(City $city, AssetStatus $status): Asset
{
    return Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($city)->create(['status' => $status]));
}

/**
 * Hand the asset to $holder as $actor, without logging the fixture.
 */
function reportTestHandOver(User $actor, Asset $asset, Employee $holder): Custody
{
    test()->actingAs($actor);

    return Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($asset, HolderType::Employee, $holder->id, AssetCondition::Good));
}

beforeEach(function () {
    [$this->city, $this->away, $this->holder] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Employee::factory()->create(['city_id' => $city->id])];
    });

    $this->it = reportTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
});

test('IT of the city moves an asset along an allowed path, with the note logged', function (AssetStatus $from, AssetStatus $to) {
    $asset = reportTestAsset($this->city, $from);
    $this->actingAs($this->it);

    $reported = app(ReportAssetCondition::class)->handle($asset, $to, '  Screen cracked  ');

    expect($reported->status)->toBe($to)
        ->and($asset->fresh()->status)->toBe($to)
        ->and($asset->fresh()->holder_type)->toBe(HolderType::Store);

    $activity = Activity::query()->where('subject_type', 'inventory_asset')->sole();

    expect($activity->event)->toBe('inventory_asset.condition_reported')
        ->and($activity->changes['status'])->toBe([$from->value, $to->value])
        ->and($activity->properties['note'])->toBe('Screen cracked')
        ->and($activity->properties['field'])->toBe('status')
        ->and($activity->shouldNotify())->toBeFalse();
})->with([
    'in stock to broken' => [AssetStatus::InStock, AssetStatus::Broken],
    'in stock to missing' => [AssetStatus::InStock, AssetStatus::Missing],
    'broken to in stock' => [AssetStatus::Broken, AssetStatus::InStock],
    'broken to missing' => [AssetStatus::Broken, AssetStatus::Missing],
    'missing found' => [AssetStatus::Missing, AssetStatus::InStock],
]);

test('any other change is refused', function (AssetStatus $from, AssetStatus $to) {
    $asset = reportTestAsset($this->city, $from);
    $this->actingAs($this->it);

    expect(fn () => app(ReportAssetCondition::class)->handle($asset, $to, null))->toThrow(InvalidAssetState::class)
        ->and($asset->fresh()->status)->toBe($from)
        ->and(Activity::query()->count())->toBe(0);
})->with([
    'in stock to in stock' => [AssetStatus::InStock, AssetStatus::InStock],
    'in stock to in use' => [AssetStatus::InStock, AssetStatus::InUse],
    'broken to broken' => [AssetStatus::Broken, AssetStatus::Broken],
    'missing to broken' => [AssetStatus::Missing, AssetStatus::Broken],
    'sold back in stock' => [AssetStatus::Sold, AssetStatus::InStock],
    'disposed to missing' => [AssetStatus::Disposed, AssetStatus::Missing],
    'to sold' => [AssetStatus::InStock, AssetStatus::Sold],
    'to disposed' => [AssetStatus::Broken, AssetStatus::Disposed],
]);

test('a held asset reported broken or missing keeps its open custody and holder', function (AssetStatus $to) {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    $custody = reportTestHandOver($this->it, $asset, $this->holder);

    app(ReportAssetCondition::class)->handle($asset->fresh(), $to, null);
    $asset = $asset->fresh();

    expect($asset->status)->toBe($to)
        ->and($asset->holder_type)->toBe(HolderType::Employee)
        ->and($asset->employee_id)->toBe($this->holder->id)
        ->and($asset->openCustody->id)->toBe($custody->id);
})->with([AssetStatus::Broken, AssetStatus::Missing]);

test('putting a held asset back in service returns it to its holder', function () {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    reportTestHandOver($this->it, $asset, $this->holder);
    Activity::withoutRecording(fn () => app(ReportAssetCondition::class)->handle($asset->fresh(), AssetStatus::Missing, null));

    $restored = app(ReportAssetCondition::class)->handle($asset->fresh(), AssetStatus::InStock, 'Found in the car');

    expect($restored->status)->toBe(AssetStatus::InUse)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InUse)
        ->and($asset->fresh()->employee_id)->toBe($this->holder->id)
        ->and(Activity::query()->where('event', 'inventory_asset.condition_reported')->sole()->changes['status'])
        ->toBe([AssetStatus::Missing->value, AssetStatus::InUse->value]);
});

test('the holder reports a problem with what they hold but cannot put it back in service', function () {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    reportTestHandOver($this->it, $asset, $this->holder);
    $this->actingAs(reportTestUser($this->city, ['inventory.view-own'], $this->holder));

    app(ReportAssetCondition::class)->handle($asset->fresh(), AssetStatus::Broken, 'It will not start');

    expect($asset->fresh()->status)->toBe(AssetStatus::Broken)
        ->and(fn () => app(ReportAssetCondition::class)->handle($asset->fresh(), AssetStatus::InStock, null))
        ->toThrow(AuthorizationException::class)
        ->and($asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('a user who neither holds the asset nor has assign cannot report it', function () {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    $this->actingAs(reportTestUser($this->city, ['inventory.view-city', 'inventory.manage']));

    expect(fn () => app(ReportAssetCondition::class)->handle($asset, AssetStatus::Broken, null))->toThrow(AuthorizationException::class)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('IT of another city cannot report this city\'s asset', function () {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    $this->actingAs(reportTestUser($this->away, ['inventory.view-city', 'inventory.assign']));

    expect(fn () => app(ReportAssetCondition::class)->handle($asset, AssetStatus::Missing, null))->toThrow(AuthorizationException::class)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('a double submit reports the asset once', function () {
    $asset = reportTestAsset($this->city, AssetStatus::InStock);
    $this->actingAs($this->it);

    app(ReportAssetCondition::class)->handle($asset, AssetStatus::Broken, null);

    expect(fn () => app(ReportAssetCondition::class)->handle($asset, AssetStatus::Broken, null))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.status_change_not_allowed', [
            'from' => AssetStatus::Broken->label(),
            'to' => AssetStatus::Broken->label(),
        ]))
        ->and(Activity::query()->where('event', 'inventory_asset.condition_reported')->count())->toBe(1);
});
