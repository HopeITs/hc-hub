<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| AssignAsset (I07, contracts §5, §6, §8): an in-stock asset is handed to an
| active employee, center or department of its city; the custody opens, the
| asset becomes in use, one named activity is logged and only an employee
| holder is notified, after commit.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function assignTestUser(City $city, array $permissions, ?Employee $employee = null): User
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

function assignTestHandOver(Asset $asset, HolderType $type, ?int $holderId, ?string $notes = null): Custody
{
    return app(AssignAsset::class)->handle($asset, $type, $holderId, AssetCondition::Good, $notes);
}

beforeEach(function () {
    [$this->city, $this->away, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [
            $city,
            City::factory()->create(),
            Asset::factory()->forCity($city)->create(['condition' => AssetCondition::Good]),
            Employee::factory()->create(['city_id' => $city->id]),
        ];
    });

    $this->actor = assignTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
});

test('an in-stock asset is handed to an active employee of its city', function () {
    $this->actingAs($this->actor);
    $tag = $this->asset->asset_tag;

    $custody = assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id, 'Charger included');

    $custody = $custody->fresh();
    $asset = $this->asset->fresh();

    expect($custody->asset_id)->toBe($asset->id)
        ->and($custody->holder_type)->toBe(HolderType::Employee)
        ->and($custody->employee_id)->toBe($this->holder->id)
        ->and($custody->center_id)->toBeNull()
        ->and($custody->department_id)->toBeNull()
        ->and($custody->handed_by)->toBe($this->actor->id)
        ->and($custody->handed_at)->not->toBeNull()
        ->and($custody->condition_out)->toBe(AssetCondition::Good)
        ->and($custody->notes)->toBe('Charger included')
        ->and($custody->open_marker)->toBe(1)
        ->and($custody->returned_at)->toBeNull()
        ->and($custody->acknowledged_at)->toBeNull()
        ->and($asset->status)->toBe(AssetStatus::InUse)
        ->and($asset->holder_type)->toBe(HolderType::Employee)
        ->and($asset->employee_id)->toBe($this->holder->id)
        ->and($asset->department_id)->toBeNull()
        ->and($asset->asset_tag)->toBe($tag)
        ->and($asset->openCustody->id)->toBe($custody->id);
});

test('a hand-over can carry the earlier moment it happened, and is dated now without one', function () {
    $this->actingAs($this->actor);
    $this->freezeTime();
    $other = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->create());

    $dated = app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good,
        handedAt: CarbonImmutable::parse('2024-03-15 00:00:00'));
    $undated = assignTestHandOver($other, HolderType::Employee, $this->holder->id);

    expect($dated->fresh()->handed_at->toDateTimeString())->toBe('2024-03-15 00:00:00')
        ->and($undated->fresh()->handed_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

test('the hand-over is logged as one assigned activity with the changed values by name', function () {
    $this->actingAs($this->actor);

    $custody = assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id);

    $activity = Activity::query()->where('subject_type', 'inventory_asset')->sole();

    expect($activity->event)->toBe('inventory_asset.assigned')
        ->and($activity->actor_id)->toBe($this->actor->id)
        ->and($activity->changes['status'])->toBe([AssetStatus::InStock->value, AssetStatus::InUse->value])
        ->and($activity->changes['holder_type'])->toBe([HolderType::Store->value, HolderType::Employee->value])
        ->and($activity->properties['field'])->toBe('status')
        ->and($activity->properties['custody_id'])->toBe($custody->id)
        ->and($activity->properties['names']['status'][1]['ar'])->toBe(__('enums.inventory.asset_status.in_use', [], 'ar'))
        ->and($activity->properties['names']['employee_id'][1])->not->toBeNull()
        ->and($activity->shouldNotify())->toBeTrue();
});

test('the holding employee is notified after commit, even when view-own is their only inventory right', function () {
    $holderUser = assignTestUser($this->city, ['inventory.view-own'], $this->holder);
    $this->actingAs($this->actor);

    assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id);

    $row = UserNotification::query()->forUser($holderUser)->sole();

    expect($row->data['key'])->toBe('notifications.events.inventory_asset.assigned_you')
        ->and($row->module)->toBe('inventory')
        ->and(UserNotification::query()->forUser($this->actor)->count())->toBe(0);
});

test('a center custody records the holding center on the custody and leaves the asset center column alone', function () {
    $this->actingAs($this->actor);
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->city->id]));

    $custody = assignTestHandOver($this->asset, HolderType::Center, $center->id);
    $asset = $this->asset->fresh();

    expect($custody->fresh()->center_id)->toBe($center->id)
        ->and($asset->status)->toBe(AssetStatus::InUse)
        ->and($asset->holder_type)->toBe(HolderType::Center)
        ->and($asset->employee_id)->toBeNull()
        ->and($asset->department_id)->toBeNull()
        ->and($asset->center_id)->toBeNull()
        ->and(Activity::query()->where('event', 'inventory_asset.assigned')->sole()->shouldNotify())->toBeFalse();
});

test('a department custody sets the asset department', function () {
    $this->actingAs($this->actor);
    $department = Activity::withoutRecording(fn () => Department::factory()->create());

    $custody = assignTestHandOver($this->asset, HolderType::Department, $department->id);
    $asset = $this->asset->fresh();

    expect($custody->fresh()->department_id)->toBe($department->id)
        ->and($asset->holder_type)->toBe(HolderType::Department)
        ->and($asset->department_id)->toBe($department->id)
        ->and($asset->employee_id)->toBeNull();
});

test('the store is not a holder an asset can be handed to', function () {
    $this->actingAs($this->actor);

    expect(fn () => assignTestHandOver($this->asset, HolderType::Store, null))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.store_not_a_holder'))
        ->and(Custody::query()->count())->toBe(0)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('a missing or inactive holder is refused', function (Closure $holder) {
    $this->actingAs($this->actor);
    [$type, $id] = Activity::withoutRecording(fn () => $holder($this->city));

    expect(fn () => assignTestHandOver($this->asset, $type, $id))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.holder_unavailable'))
        ->and(Custody::query()->count())->toBe(0)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
})->with([
    'inactive employee' => fn (City $city): array => [HolderType::Employee, Employee::factory()->inactive()->create(['city_id' => $city->id])->id],
    'unknown employee' => fn (City $city): array => [HolderType::Employee, 999_999_999],
    'no employee id' => fn (City $city): array => [HolderType::Employee, null],
    'inactive center' => fn (City $city): array => [HolderType::Center, Center::factory()->create(['city_id' => $city->id, 'is_active' => false])->id],
    'unknown department' => fn (City $city): array => [HolderType::Department, 999_999_999],
]);

test('a holder in another city is refused unless the actor sees every city', function () {
    $this->actingAs($this->actor);
    [$employee, $center] = Activity::withoutRecording(fn (): array => [
        Employee::factory()->create(['city_id' => $this->away->id]),
        Center::factory()->create(['city_id' => $this->away->id]),
    ]);

    expect(fn () => assignTestHandOver($this->asset, HolderType::Employee, $employee->id))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.holder_outside_city'))
        ->and(fn () => assignTestHandOver($this->asset, HolderType::Center, $center->id))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.holder_outside_city'))
        ->and(Custody::query()->count())->toBe(0);

    $this->actingAs(assignTestUser($this->city, ['inventory.view-all', 'inventory.assign']));

    assignTestHandOver($this->asset, HolderType::Employee, $employee->id);

    expect($this->asset->fresh()->employee_id)->toBe($employee->id);
});

test('a user without assign cannot hand an asset over', function () {
    $this->actingAs(assignTestUser($this->city, ['inventory.view-city', 'inventory.manage']));

    expect(fn () => assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id))
        ->toThrow(AuthorizationException::class)
        ->and(Custody::query()->count())->toBe(0);
});

test('an actor of another city cannot hand this city\'s asset over', function () {
    $this->actingAs(assignTestUser($this->away, ['inventory.view-city', 'inventory.assign']));

    expect(fn () => assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id))
        ->toThrow(AuthorizationException::class)
        ->and(Custody::query()->count())->toBe(0)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('a double submit hands the asset over once', function () {
    $this->actingAs($this->actor);

    assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id);

    expect(fn () => assignTestHandOver($this->asset, HolderType::Employee, $this->holder->id))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.not_assignable'))
        ->and(Custody::query()->count())->toBe(1)
        ->and(Activity::query()->where('event', 'inventory_asset.assigned')->count())->toBe(1);
});
