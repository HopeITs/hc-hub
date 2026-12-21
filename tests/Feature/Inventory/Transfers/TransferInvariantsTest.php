<?php

use App\Models\Activity;
use App\Models\Permission;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Actions\Transfers\AddTransferItems;
use Modules\Inventory\Actions\Transfers\CancelTransfer;
use Modules\Inventory\Actions\Transfers\CloseTransfer;
use Modules\Inventory\Actions\Transfers\CreateTransfer;
use Modules\Inventory\Actions\Transfers\ReceiveTransferItem;
use Modules\Inventory\Actions\Transfers\SendTransfer;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;

/*
| Contracts §6 invariants 3, 4, 5 and 7 under the transfer Actions (I12).
*/

/**
 * @param  list<string>  $permissions
 */
function transferInvariantUser(City $city, array $permissions): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $employee = Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

beforeEach(function () {
    [$this->source, $this->dest, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $source = City::factory()->create();

        return [$source, City::factory()->create(), Asset::factory()->forCity($source)->create(), Employee::factory()->create(['city_id' => $source->id])];
    });

    $this->sender = transferInvariantUser($this->source, ['inventory.view-city', 'inventory.transfer', 'inventory.assign']);
    $this->receiver = transferInvariantUser($this->dest, ['inventory.view-city', 'inventory.transfer']);
    $this->data = ['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id];
});

/** An in-transit transfer holding the asset, built straight from the factory. */
function transferInvariantInTransit(object $test, ?Asset $asset = null): Transfer
{
    return Activity::withoutRecording(fn () => Transfer::factory()->inTransit()->holding([$asset ?? $test->asset])
        ->create(['from_city_id' => $test->source->id, 'to_city_id' => $test->dest->id]));
}

test('invariant 3: only an in-stock asset goes on a transfer', function (AssetStatus $status) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create(['status' => $status]));
    $this->actingAs($this->sender);

    expect(fn () => app(CreateTransfer::class)->handle($this->data, [$asset->id]))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_not_in_stock', ['tag' => $asset->asset_tag]))
        ->and(Transfer::query()->count())->toBe(0);
})->with([AssetStatus::InUse, AssetStatus::Broken, AssetStatus::Missing, AssetStatus::Sold, AssetStatus::Disposed]);

test('invariant 4: an asset in transit cannot be handed over', function () {
    transferInvariantInTransit($this);
    $this->actingAs($this->sender);

    expect(fn () => app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.in_transit'))
        ->and(Custody::query()->count())->toBe(0)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('invariant 4: an asset in transit cannot be returned', function () {
    $custody = Activity::withoutRecording(fn () => Custody::factory()->create(['asset_id' => $this->asset->id, 'employee_id' => $this->holder->id]));
    transferInvariantInTransit($this);
    $this->actingAs($this->sender);

    expect(fn () => app(ReturnAsset::class)->handle($custody, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.in_transit'))
        ->and($custody->fresh()->returned_at)->toBeNull();
});

test('invariant 4: an asset in transit cannot be added to another transfer', function () {
    transferInvariantInTransit($this);
    $spare = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    $this->actingAs($this->sender);
    $draft = app(CreateTransfer::class)->handle($this->data, [$spare->id]);

    expect(fn () => app(CreateTransfer::class)->handle($this->data, [$this->asset->id]))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_on_transfer', ['tag' => $this->asset->asset_tag]))
        ->and(fn () => app(AddTransferItems::class)->handle($draft, [$this->asset->id]))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_on_transfer', ['tag' => $this->asset->asset_tag]))
        ->and($draft->items()->count())->toBe(1);
});

test('an asset counts as in transit only while its transfer is in transit and the item is not received', function () {
    $draft = Activity::withoutRecording(fn () => Transfer::factory()->holding([$this->asset])->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));

    expect($this->asset->isInTransit())->toBeFalse();

    $this->actingAs($this->sender);
    app(SendTransfer::class)->handle($draft);

    expect($this->asset->isInTransit())->toBeTrue()
        ->and(Asset::query()->with('inTransitItem.transfer')->find($this->asset->id)->inTransitItem->transfer->id)->toBe($draft->id);

    $this->actingAs($this->receiver);
    app(ReceiveTransferItem::class)->handle($draft, $this->asset->id);

    expect($this->asset->isInTransit())->toBeFalse()
        ->and(Asset::query()->with('inTransitItem')->find($this->asset->id)->inTransitItem)->toBeNull();
});

test('an asset is no longer in transit once the transfer is closed', function () {
    $transfer = transferInvariantInTransit($this);
    $this->actingAs($this->receiver);

    app(CloseTransfer::class)->handle($transfer, 'Not delivered');

    expect($this->asset->isInTransit())->toBeFalse();
});

test('a cancelled draft does not hold its assets', function () {
    $draft = Activity::withoutRecording(fn () => Transfer::factory()->holding([$this->asset])->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));
    $this->actingAs($this->sender);

    app(CancelTransfer::class)->handle($draft);

    $custody = app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);

    expect($custody->open_marker)->toBe(Custody::OPEN);
});

test('invariant 4: a draft does not block a hand-over, but then the send fails', function () {
    $this->actingAs($this->sender);
    $draft = app(CreateTransfer::class)->handle($this->data, [$this->asset->id]);

    app(AssignAsset::class)->handle($this->asset, HolderType::Employee, $this->holder->id, AssetCondition::Good);

    expect(fn () => app(SendTransfer::class)->handle($draft))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_not_sendable', ['tag' => $this->asset->asset_tag]))
        ->and($draft->fresh()->status->value)->toBe('draft')
        ->and($this->asset->fresh()->city_id)->toBe($this->source->id);
});

test('invariant 5: the city and center of an asset change only when it is received', function () {
    $fromCenter = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->source->id]));
    $toCenter = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->dest->id]));
    $this->asset->forceFill(['center_id' => $fromCenter->id])->saveQuietly();
    $place = fn (): array => $this->asset->fresh()->only(['city_id', 'center_id']);
    $start = $place();
    $this->actingAs($this->sender);

    $transfer = app(CreateTransfer::class)->handle([...$this->data, 'from_center_id' => $fromCenter->id, 'to_center_id' => $toCenter->id], [$this->asset->id]);
    expect($place())->toBe($start);

    $spare = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create(['center_id' => $fromCenter->id]));
    app(AddTransferItems::class)->handle($transfer, [$spare->id]);
    expect($place())->toBe($start);

    app(SendTransfer::class)->handle($transfer);
    expect($place())->toBe($start);

    $this->actingAs($this->receiver);
    app(ReceiveTransferItem::class)->handle($transfer, $this->asset->id);

    expect($place())->toBe(['city_id' => $this->dest->id, 'center_id' => $toCenter->id])
        ->and($spare->fresh()->only(['city_id', 'center_id']))->toBe(['city_id' => $this->source->id, 'center_id' => $fromCenter->id]);

    app(CloseTransfer::class)->handle($transfer, 'The other one is lost');

    expect($spare->fresh()->only(['city_id', 'center_id']))->toBe(['city_id' => $this->source->id, 'center_id' => $fromCenter->id])
        ->and($spare->fresh()->status)->toBe(AssetStatus::Missing);
});

test('invariant 7: the tag never changes through the transfer actions', function () {
    $tag = $this->asset->asset_tag;
    $this->actingAs($this->sender);
    $transfer = app(SendTransfer::class)->handle(app(CreateTransfer::class)->handle($this->data, [$this->asset->id]));

    $this->actingAs($this->receiver);
    app(ReceiveTransferItem::class)->handle($transfer, $this->asset->id);

    expect($this->asset->fresh()->asset_tag)->toBe($tag)
        ->and(Activity::query()->where('subject_id', $this->asset->id)->pluck('changes')->flatMap(fn (array $changes): array => array_keys($changes))->all())
        ->not->toContain('asset_tag');
});

test('isOnOpenTransfer is true for a draft and an in-transit item, false once received or cancelled', function () {
    $other = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());

    expect($this->asset->isOnOpenTransfer())->toBeFalse();

    $draft = Activity::withoutRecording(fn () => Transfer::factory()->draft()->holding([$this->asset])->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));

    expect($this->asset->isOnOpenTransfer())->toBeTrue()
        ->and($other->isOnOpenTransfer())->toBeFalse()
        ->and(Asset::query()->onOpenTransfer()->pluck('id')->all())->toBe([$this->asset->id]);

    $draft->forceFill(['status' => TransferStatus::Cancelled])->saveQuietly();
    expect($this->asset->isOnOpenTransfer())->toBeFalse();

    $moving = transferInvariantInTransit($this, $other);
    expect($other->isOnOpenTransfer())->toBeTrue();

    $moving->items()->update(['received_at' => now()]);
    expect($other->isOnOpenTransfer())->toBeFalse();
});
