<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Models\UserNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| Contracts §6 invariants 1, 2, 3 and 7 under the custody Actions (I07).
*/

/**
 * @param  list<string>  $permissions
 */
function invariantTestUser(City $city, array $permissions, ?Employee $employee = null): User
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

/**
 * Invariant 2: in use with exactly one open custody; in stock with none and
 * the store as holder; broken or missing with at most one.
 */
function expectCustodyInvariantHolds(Asset $asset): void
{
    $asset = $asset->fresh();
    $open = Custody::query()->where('asset_id', $asset->id)->open()->count();

    match ($asset->status) {
        AssetStatus::InUse => expect($open)->toBe(1),
        AssetStatus::InStock => expect($open)->toBe(0)
            ->and($asset->holder_type)->toBe(HolderType::Store)
            ->and($asset->employee_id)->toBeNull()
            ->and($asset->department_id)->toBeNull(),
        AssetStatus::Broken, AssetStatus::Missing => expect($open)->toBeLessThanOrEqual(1),
        AssetStatus::Sold, AssetStatus::Disposed => expect($open)->toBe(0),
    };
}

beforeEach(function () {
    [$this->city, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, Asset::factory()->forCity($city)->create(), Employee::factory()->create(['city_id' => $city->id])];
    });

    $this->it = invariantTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->actingAs($this->it);
});

test('invariant 1: a second hand-over of the same asset fails', function () {
    $other = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));

    app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);

    expect(fn () => app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $other->id, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class)
        ->and(Custody::query()->where('asset_id', $this->asset->id)->open()->count())->toBe(1)
        ->and($this->asset->fresh()->employee_id)->toBe($this->holder->id);
});

test('invariant 1: the database refuses a second open custody inserted directly', function () {
    $custody = app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);

    expect(fn () => Custody::factory()->create(['asset_id' => $this->asset->id, 'employee_id' => $this->holder->id]))
        ->toThrow(UniqueConstraintViolationException::class);

    app(ReturnAsset::class)->handle($custody, AssetCondition::Good);

    expect(Custody::factory()->returned()->create(['asset_id' => $this->asset->id, 'employee_id' => $this->holder->id])->open_marker)->toBeNull()
        ->and(Custody::query()->where('asset_id', $this->asset->id)->count())->toBe(2);
});

test('a hand-over that rolls back writes nothing and notifies nobody', function () {
    $holderUser = invariantTestUser($this->city, ['inventory.view-own'], $this->holder);
    Event::listen('eloquent.updated: '.Asset::class, function (): void {
        throw new RuntimeException('Simulated failure after the activity was recorded');
    });

    expect(fn () => app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good))
        ->toThrow(RuntimeException::class)
        ->and(Custody::query()->count())->toBe(0)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock)
        ->and(Activity::query()->count())->toBe(0)
        ->and(UserNotification::query()->forUser($holderUser)->count())->toBe(0);
});

test('invariant 2: status follows custody through a hand-over, a report, a return and a second hand-over', function () {
    $tag = $this->asset->asset_tag;
    expectCustodyInvariantHolds($this->asset);

    $custody = app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);
    expectCustodyInvariantHolds($this->asset);

    app(ReportAssetCondition::class)->handle($this->asset->fresh(), AssetStatus::Broken, null);
    expectCustodyInvariantHolds($this->asset);
    expect(Custody::query()->where('asset_id', $this->asset->id)->open()->count())->toBe(1);

    app(ReturnAsset::class)->handle($custody, AssetCondition::Poor, markBroken: true);
    expectCustodyInvariantHolds($this->asset);

    app(ReportAssetCondition::class)->handle($this->asset->fresh(), AssetStatus::InStock, null);
    expectCustodyInvariantHolds($this->asset);

    app(AssignAsset::class)->handle($this->asset->fresh(), HolderType::Employee, $this->holder->id, AssetCondition::Fair);
    expectCustodyInvariantHolds($this->asset);

    expect($this->asset->fresh()->asset_tag)->toBe($tag)
        ->and(Custody::query()->where('asset_id', $this->asset->id)->count())->toBe(2);
});

test('invariant 3: only an in-stock asset is handed over', function (AssetStatus $status) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->create(['status' => $status]));

    expect(fn () => app(AssignAsset::class)->handle($asset, HolderType::Employee, $this->holder->id, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.not_assignable'))
        ->and($asset->fresh()->status)->toBe($status)
        ->and(Custody::query()->count())->toBe(0);
})->with([AssetStatus::Broken, AssetStatus::Missing, AssetStatus::Sold, AssetStatus::Disposed]);

test('invariant 7: the tag never changes through the custody actions', function () {
    $tag = $this->asset->asset_tag;

    $custody = app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);
    app(ReturnAsset::class)->handle($custody, AssetCondition::Good);
    app(ReportAssetCondition::class)->handle($this->asset->fresh(), AssetStatus::Missing, null);

    expect($this->asset->fresh()->asset_tag)->toBe($tag)
        ->and(Activity::query()->where('subject_id', $this->asset->id)->pluck('changes')->flatMap(fn (array $changes): array => array_keys($changes))->all())
        ->not->toContain('asset_tag');
});
