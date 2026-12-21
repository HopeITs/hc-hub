<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| AcknowledgeCustody (I07, D9): the holding employee confirms receipt of
| their own custody; a center or department custody is confirmed by a user
| with `inventory.assign` in the asset's city. A second click changes nothing.
*/

/**
 * @param  list<string>  $permissions
 */
function acknowledgeTestUser(City $city, array $permissions, ?Employee $employee = null): User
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
 * Hand $asset over as $actor, without logging the fixture.
 */
function acknowledgeTestOpen(User $actor, Asset $asset, HolderType $type, int $holderId): Custody
{
    test()->actingAs($actor);

    return Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($asset, $type, $holderId, AssetCondition::Good));
}

beforeEach(function () {
    [$this->city, $this->away, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Asset::factory()->forCity($city)->create(), Employee::factory()->create(['city_id' => $city->id])];
    });

    $this->it = acknowledgeTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->holderUser = acknowledgeTestUser($this->city, ['inventory.view-own'], $this->holder);
});

test('the holding employee confirms receipt of their custody', function () {
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    $this->actingAs($this->holderUser);

    $acknowledged = app(AcknowledgeCustody::class)->handle($custody)->fresh();

    expect($acknowledged->acknowledged_at)->not->toBeNull()
        ->and($acknowledged->acknowledged_by)->toBe($this->holderUser->id)
        ->and($acknowledged->open_marker)->toBe(1);

    $activity = Activity::query()->where('subject_type', 'inventory_asset')->sole();

    expect($activity->event)->toBe('inventory_asset.custody_acknowledged')
        ->and($activity->subject_id)->toBe($this->asset->id)
        ->and($activity->properties['custody_id'])->toBe($custody->id)
        ->and($activity->shouldNotify())->toBeFalse();
});

test('a second confirmation is a no-op that logs nothing more', function () {
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    $this->actingAs($this->holderUser);

    $first = app(AcknowledgeCustody::class)->handle($custody)->fresh();
    $this->travel(5)->minutes();
    $second = app(AcknowledgeCustody::class)->handle($custody->fresh())->fresh();

    expect($second->acknowledged_at->equalTo($first->acknowledged_at))->toBeTrue()
        ->and(Activity::query()->where('event', 'inventory_asset.custody_acknowledged')->count())->toBe(1);
});

test('nobody else confirms an employee custody, not even IT of the city', function (string $who) {
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    $this->actingAs($who === 'it' ? $this->it : acknowledgeTestUser($this->city, ['inventory.view-own']));

    expect(fn () => app(AcknowledgeCustody::class)->handle($custody))->toThrow(AuthorizationException::class)
        ->and($custody->fresh()->acknowledged_at)->toBeNull();
})->with(['it', 'another employee']);

test('a center custody is confirmed by a user with assign in the asset city', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->city->id]));
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Center, $center->id);
    $confirmer = acknowledgeTestUser($this->city, ['inventory.assign']);
    $this->actingAs($confirmer);

    $acknowledged = app(AcknowledgeCustody::class)->handle($custody)->fresh();

    expect($acknowledged->acknowledged_by)->toBe($confirmer->id);
});

test('a center custody is not confirmed from another city or without assign', function (string $who) {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->city->id]));
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Center, $center->id);
    $this->actingAs($who === 'other city' ? acknowledgeTestUser($this->away, ['inventory.assign']) : acknowledgeTestUser($this->city, ['inventory.view-city']));

    expect(fn () => app(AcknowledgeCustody::class)->handle($custody))->toThrow(AuthorizationException::class)
        ->and($custody->fresh()->acknowledged_at)->toBeNull();
})->with(['other city', 'view only']);

test('a returned custody cannot be confirmed', function () {
    $custody = acknowledgeTestOpen($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    Activity::withoutRecording(fn () => app(ReturnAsset::class)->handle($custody, AssetCondition::Good));
    $this->actingAs($this->holderUser);

    expect(fn () => app(AcknowledgeCustody::class)->handle($custody->fresh()))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.custody_closed'))
        ->and($custody->fresh()->acknowledged_at)->toBeNull()
        ->and(Activity::query()->where('event', 'inventory_asset.custody_acknowledged')->count())->toBe(0);
});
