<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\UpdateAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;

/*
| CreateAsset and UpdateAsset (I04, contracts §5): created in stock in the IT
| store, only descriptive fields ever updated, serial numbers normalised and
| unique, price kept out of the activity log and shown only to managers.
*/

/**
 * A signed-in user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function assetWriter(City $city, array $permissions = ['inventory.manage']): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function createAsset(City $city, array $overrides = []): Asset
{
    return app(CreateAsset::class)->handle([
        'category_id' => Category::factory()->create()->id,
        'condition' => AssetCondition::New->value,
        'city_id' => $city->id,
        ...$overrides,
    ]);
}

beforeEach(function () {
    $this->city = City::factory()->create(['slug' => 'HMS']);
    $this->away = City::factory()->create();
});

test('a user without manage cannot create an asset', function () {
    $this->actingAs(assetWriter($this->city, ['inventory.view-city', 'inventory.assign']));

    expect(fn () => createAsset($this->city))->toThrow(AuthorizationException::class)
        ->and(Asset::query()->count())->toBe(0);
});

test('a manager cannot create an asset in another city', function () {
    $this->actingAs(assetWriter($this->city));

    expect(fn () => createAsset($this->away))->toThrow(AuthorizationException::class)
        ->and(Asset::query()->count())->toBe(0);
});

test('a manager cannot update an asset in another city', function () {
    $this->actingAs(assetWriter($this->city));
    $asset = Asset::factory()->forCity($this->away)->create(['brand' => 'HP']);

    expect(fn () => app(UpdateAsset::class)->handle($asset, ['brand' => 'Dell']))->toThrow(AuthorizationException::class)
        ->and($asset->fresh()->brand)->toBe('HP');
});

test('an asset is created in stock, held by the store, with a generated tag', function () {
    $this->actingAs(assetWriter($this->city));
    $center = Center::factory()->create(['city_id' => $this->city->id]);

    $asset = createAsset($this->city, [
        'center_id' => $center->id,
        'brand' => 'Lenovo',
        'specs' => ['cpu' => 'i5', 'ram' => '16GB'],
        'purchase_price' => '850.50',
        'currency' => 'USD',
        'status' => AssetStatus::InUse->value,
        'holder_type' => HolderType::Employee->value,
        'employee_id' => Employee::factory()->create()->id,
    ])->fresh();

    expect($asset->status)->toBe(AssetStatus::InStock)
        ->and($asset->holder_type)->toBe(HolderType::Store)
        ->and($asset->employee_id)->toBeNull()
        ->and($asset->department_id)->toBeNull()
        ->and($asset->asset_tag)->toBe('HMS-GEN-0001')
        ->and($asset->center_id)->toBe($center->id)
        ->and($asset->specs)->toBe(['cpu' => 'i5', 'ram' => '16GB'])
        ->and($asset->purchase_price)->toBe('850.50');
});

test('a center outside the chosen city is refused', function () {
    $this->actingAs(assetWriter($this->city));
    $center = Center::factory()->create(['city_id' => $this->away->id]);

    expect(fn () => createAsset($this->city, ['center_id' => $center->id]))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.center_outside_city'))
        ->and(Asset::query()->count())->toBe(0);
});

test('update ignores status, holder, city, center and tag even when forged', function () {
    $this->actingAs(assetWriter($this->city));
    $asset = createAsset($this->city);
    $before = $asset->fresh();

    $updated = app(UpdateAsset::class)->handle($asset, [
        'brand' => 'Dell',
        'condition' => AssetCondition::Fair->value,
        'status' => AssetStatus::Sold->value,
        'holder_type' => HolderType::Department->value,
        'employee_id' => Employee::factory()->create()->id,
        'department_id' => Department::factory()->create()->id,
        'city_id' => $this->away->id,
        'center_id' => Center::factory()->create(['city_id' => $this->away->id])->id,
        'asset_tag' => 'XXX-GEN-0001',
        'last_verified_at' => now(),
    ])->fresh();

    expect($updated->brand)->toBe('Dell')
        ->and($updated->condition)->toBe(AssetCondition::Fair)
        ->and($updated->status)->toBe(AssetStatus::InStock)
        ->and($updated->holder_type)->toBe(HolderType::Store)
        ->and($updated->employee_id)->toBeNull()
        ->and($updated->department_id)->toBeNull()
        ->and($updated->city_id)->toBe($this->city->id)
        ->and($updated->center_id)->toBeNull()
        ->and($updated->asset_tag)->toBe($before->asset_tag)
        ->and($updated->last_verified_at)->toBeNull();
});

test('a serial number is stored trimmed and upper-cased, and an empty one as null', function (string $given, ?string $stored) {
    $this->actingAs(assetWriter($this->city));

    expect(createAsset($this->city, ['serial_number' => $given])->fresh()->serial_number)->toBe($stored);
})->with([
    'padded lower case' => ['  ab-12x ', 'AB-12X'],
    'empty' => ['', null],
    'blank' => ['   ', null],
]);

test('a serial number another asset already has is refused on create and on update', function () {
    $this->actingAs(assetWriter($this->city, ['inventory.manage', 'inventory.view-city']));
    $existing = createAsset($this->city, ['serial_number' => 'SN-100']);
    $other = createAsset($this->city);

    $refusal = null;

    try {
        createAsset($this->city, ['serial_number' => ' sn-100 ']);
    } catch (InvalidAssetState $exception) {
        $refusal = $exception;
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->getMessage())->toBe(__('inventory.errors.duplicate_serial', ['tag' => $existing->asset_tag]))
        ->and($refusal->existingAssetId)->toBe($existing->id)
        ->and(fn () => app(UpdateAsset::class)->handle($other, ['serial_number' => 'sn-100']))->toThrow(InvalidAssetState::class)
        ->and(Asset::query()->count())->toBe(2)
        ->and(app(UpdateAsset::class)->handle($existing, ['serial_number' => 'sn-100', 'brand' => 'HP'])->brand)->toBe('HP');
});

test('creating and updating record activity with the price redacted', function () {
    $this->actingAs(assetWriter($this->city));
    $asset = createAsset($this->city, ['purchase_price' => '1234.56', 'currency' => 'USD']);

    app(UpdateAsset::class)->handle($asset, ['purchase_price' => '999.99', 'notes' => 'Screen replaced']);

    $activities = Activity::query()->where('subject_type', 'inventory_asset')->where('subject_id', $asset->id)->orderBy('id')->get();

    expect($activities->pluck('event')->all())->toBe(['inventory_asset.created', 'inventory_asset.updated'])
        ->and($activities->first()->module)->toBe('inventory')
        ->and($activities->first()->properties['label'])->toBe($asset->asset_tag)
        ->and($activities->last()->changes['purchase_price'])->toBe([Asset::ACTIVITY_REDACTED, Asset::ACTIVITY_REDACTED])
        ->and($activities->last()->changes['notes'][1])->toBe('Screen replaced')
        ->and(json_encode($activities->toArray()))->not->toContain('1234.56')->not->toContain('999.99');
});

test('the price is answered only to a user who may update the asset', function () {
    $manager = assetWriter($this->city);
    $this->actingAs($manager);
    $asset = createAsset($this->city, ['purchase_price' => '420.00', 'currency' => 'EUR'])->fresh();

    expect($asset->purchasePriceFor($manager))->toBe(['amount' => '420.00', 'currency' => 'EUR'])
        ->and($asset->purchasePriceFor(assetWriter($this->city, ['inventory.view-all', 'inventory.assign'])))->toBeNull()
        ->and($asset->purchasePriceFor(assetWriter($this->away)))->toBeNull()
        ->and($asset->toArray())->not->toHaveKey('purchase_price')->not->toHaveKey('currency');
});
