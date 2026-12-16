<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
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
| ReturnAsset (I07, contracts §5, D7): the open custody closes and the asset
| goes back to the IT store in stock, or broken when it came back poor and
| was flagged; its condition follows the returned one.
*/

/**
 * @param  list<string>  $permissions
 */
function returnTestUser(City $city, array $permissions): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

beforeEach(function () {
    [$this->city, $this->away, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Asset::factory()->forCity($city)->create(['condition' => AssetCondition::Good]), Employee::factory()->create(['city_id' => $city->id])];
    });

    $this->it = returnTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->actingAs($this->it);
    $this->custody = Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)
        ->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good, 'Handed with bag'));
});

test('a returned asset goes back to the store in stock, in its returned condition', function () {
    $tag = $this->asset->asset_tag;

    $returned = app(ReturnAsset::class)->handle($this->custody, AssetCondition::Fair, 'Scratched lid')->fresh();
    $asset = $this->asset->fresh();

    expect($returned->returned_at)->not->toBeNull()
        ->and($returned->received_by)->toBe($this->it->id)
        ->and($returned->condition_in)->toBe(AssetCondition::Fair)
        ->and($returned->open_marker)->toBeNull()
        ->and($returned->notes)->toBe("Handed with bag\nScratched lid")
        ->and($asset->status)->toBe(AssetStatus::InStock)
        ->and($asset->holder_type)->toBe(HolderType::Store)
        ->and($asset->employee_id)->toBeNull()
        ->and($asset->department_id)->toBeNull()
        ->and($asset->condition)->toBe(AssetCondition::Fair)
        ->and($asset->asset_tag)->toBe($tag)
        ->and($asset->openCustody)->toBeNull();

    $activity = Activity::query()->where('subject_type', 'inventory_asset')->sole();

    expect($activity->event)->toBe('inventory_asset.returned')
        ->and($activity->changes['status'])->toBe([AssetStatus::InUse->value, AssetStatus::InStock->value])
        ->and($activity->changes['condition'])->toBe([AssetCondition::Good->value, AssetCondition::Fair->value])
        ->and($activity->properties['custody_id'])->toBe($this->custody->id)
        ->and($activity->shouldNotify())->toBeFalse();
});

test('a return without a note keeps the hand-over note', function () {
    expect(app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good)->fresh()->notes)->toBe('Handed with bag');
});

test('an asset returned poor and flagged goes back to the store as broken', function () {
    app(ReturnAsset::class)->handle($this->custody, AssetCondition::Poor, markBroken: true);
    $asset = $this->asset->fresh();

    expect($asset->status)->toBe(AssetStatus::Broken)
        ->and($asset->holder_type)->toBe(HolderType::Store)
        ->and($asset->employee_id)->toBeNull()
        ->and($asset->condition)->toBe(AssetCondition::Poor)
        ->and($this->custody->fresh()->open_marker)->toBeNull();
});

test('only a poor return can be flagged broken', function () {
    expect(fn () => app(ReturnAsset::class)->handle($this->custody, AssetCondition::Fair, markBroken: true))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.mark_broken_needs_poor'))
        ->and($this->custody->fresh()->open_marker)->toBe(1)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InUse);
});

test('an asset reported broken while held comes back in stock when returned unflagged', function () {
    Activity::withoutRecording(fn () => app(ReportAssetCondition::class)->handle($this->asset->fresh(), AssetStatus::Broken, null));

    app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good);

    expect($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('a double submit returns the asset once', function () {
    app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good);

    expect(fn () => app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.custody_closed'))
        ->and(Activity::query()->where('event', 'inventory_asset.returned')->count())->toBe(1);
});

test('a user without assign cannot take an asset back', function () {
    $this->actingAs(returnTestUser($this->city, ['inventory.view-city', 'inventory.manage']));

    expect(fn () => app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good))->toThrow(AuthorizationException::class)
        ->and($this->custody->fresh()->open_marker)->toBe(1);
});

test('an actor of another city cannot take this city\'s asset back', function () {
    $this->actingAs(returnTestUser($this->away, ['inventory.view-city', 'inventory.assign']));

    expect(fn () => app(ReturnAsset::class)->handle($this->custody, AssetCondition::Good))->toThrow(AuthorizationException::class)
        ->and($this->custody->fresh()->open_marker)->toBe(1)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InUse);
});
