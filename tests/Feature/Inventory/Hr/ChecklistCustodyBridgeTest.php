<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Checklists\ChecklistWorkflow;
use Modules\Hr\Support\Checklists\EquipmentRegister;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\Custody;

/*
| I09 slice 1: an HR checklist line and the asset register tell one story.
| Delivering a line with a chosen device opens a custody in the same
| transaction; receiving it back closes that custody; a line without a device
| behaves exactly as before; Hr reaches Inventory only through the
| EquipmentRegister contract.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function bridgeUser(City $city, array $permissions, ?Employee $employee = null): User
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
 * @param  array<string, mixed>  $attributes
 */
function bridgeAsset(City $city, ?Category $category = null, array $attributes = []): Asset
{
    return Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($city)->inStock()->create(
        ($category === null ? [] : ['category_id' => $category->id]) + $attributes,
    ));
}

function bridgeChecklist(Employee $holder, ChecklistItem $item, User $deliverer): Checklist
{
    return Checklist::query()->create([
        'item_id' => $item->id,
        'employee_id' => $holder->id,
        'delivered_id' => $deliverer->employee_id,
        'delivered_status' => 'pending',
    ]);
}

/**
 * Deliver $checklist with $asset as the deliverer, then ask $receiver to take it back.
 */
function bridgeDeliverAndAskReturn(Checklist $checklist, Asset $asset, User $deliverer, User $receiver, Employee $holder): Checklist
{
    test()->actingAs($deliverer);
    app(ChecklistWorkflow::class)->markDelivered($checklist->id, (int) $deliverer->employee_id, null, null, $asset->id);
    app(ChecklistWorkflow::class)->initiateReturn($checklist->id, $holder, (int) $receiver->employee_id);

    return $checklist->fresh();
}

beforeEach(function () {
    $this->city = Activity::withoutRecording(fn () => City::factory()->create());
    $this->otherCity = Activity::withoutRecording(fn () => City::factory()->create());
    $this->laptops = Category::factory()->create(['name_en' => 'Laptop', 'name_ar' => 'حاسوب محمول', 'slug' => 'laptop']);
    $this->phones = Category::factory()->create(['name_en' => 'Phone', 'name_ar' => 'هاتف', 'slug' => 'phone']);
    $this->item = ChecklistItem::query()->updateOrCreate(['name' => 'Laptop'], ['order' => 1]);
    $this->holder = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $this->deliverer = bridgeUser($this->city, ['checklists.deliver', 'checklists.view-own', 'inventory.view-city', 'inventory.assign']);
    $this->receiver = bridgeUser($this->city, ['checklists.receive', 'checklists.view-own', 'inventory.view-city', 'inventory.assign']);
});

test('delivering with a device opens a custody and copies the device onto the line', function () {
    $asset = bridgeAsset($this->city, $this->laptops, ['brand' => 'Dell', 'model' => 'Latitude 5440', 'serial_number' => 'SN-BRIDGE-1']);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer);
    app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, 'with charger', null, $asset->id);

    $custody = Custody::query()->where('asset_id', $asset->id)->sole();
    $row = $row->fresh();

    expect($custody->checklist_id)->toBe($row->id)
        ->and($custody->employee_id)->toBe($this->holder->id)
        ->and($custody->isOpen())->toBeTrue()
        ->and($asset->fresh()->status)->toBe(AssetStatus::InUse)
        ->and($asset->fresh()->employee_id)->toBe($this->holder->id)
        ->and($row->delivered_status)->toBe('delivered')
        ->and($row->asset_id)->toBe($asset->id)
        ->and($row->brand)->toBe('Dell')
        ->and($row->model)->toBe('Latitude 5440')
        ->and($row->serial)->toBe('SN-BRIDGE-1');
});

test('a delivery rolls back fully when the asset cannot be handed over', function (string $state) {
    $asset = bridgeAsset($this->city, $this->laptops);
    Activity::withoutRecording(fn () => $asset->forceFill(['status' => AssetStatus::from($state)])->save());
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer);

    expect(fn () => app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, null, null, $asset->id))
        ->toThrow(DomainException::class);

    expect($row->fresh()->delivered_status)->toBe('pending')
        ->and($row->fresh()->asset_id)->toBeNull()
        ->and($row->fresh()->brand)->toBeNull()
        ->and(Custody::query()->count())->toBe(0)
        ->and($asset->fresh()->status->value)->toBe($state);
})->with(['in_use', 'broken']);

test('through the page a refused delivery is a shown error, not an exception, and nothing is written', function () {
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $page = Livewire::actingAs($this->deliverer)->test('hr::checklists.index')
        ->call('openDevicePicker', $row->id)
        ->call('chooseDevice', $asset->id)
        ->assertSet('showDeviceModal', false);

    // Someone else breaks it between choosing and confirming.
    Activity::withoutRecording(fn () => $asset->forceFill(['status' => AssetStatus::Broken])->save());

    $page->call('markDelivered', $row->id)->assertHasErrors('delivery')->assertSet('devices', []);

    expect($row->fresh()->delivered_status)->toBe('pending')
        ->and($row->fresh()->asset_id)->toBeNull()
        ->and(Custody::query()->count())->toBe(0);

    // The refused choice is forgotten, so the line can still go out without a device.
    $page->call('markDelivered', $row->id)->assertHasNoErrors();

    expect($row->fresh()->delivered_status)->toBe('delivered')
        ->and($row->fresh()->asset_id)->toBeNull()
        ->and(Custody::query()->count())->toBe(0);
});

test('a forged asset id is refused and nothing is written', function () {
    $foreign = bridgeAsset($this->otherCity, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer);

    expect(fn () => app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, null, null, $foreign->id))
        ->toThrow(DomainException::class)
        ->and(fn () => app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, null, null, 987654))
        ->toThrow(DomainException::class);

    expect($row->fresh()->delivered_status)->toBe('pending')
        ->and(Custody::query()->count())->toBe(0)
        ->and($foreign->fresh()->status)->toBe(AssetStatus::InStock);

    $page = Livewire::actingAs($this->deliverer)->test('hr::checklists.index')
        ->call('openDevicePicker', $row->id)
        ->call('chooseDevice', $foreign->id)
        ->assertHasErrors('device');

    expect($page->instance()->devices)->toBe([]);
});

test('a device of another city is not offered for an employee of that city by a deliverer of this one', function () {
    $faraway = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->otherCity->id]));
    $row = bridgeChecklist($faraway, $this->item, $this->deliverer);
    $inTheirCity = bridgeAsset($this->otherCity, $this->laptops);

    $register = app(EquipmentRegister::class);

    expect($register->offeredFor($this->deliverer, [$row]))->toBe([])
        ->and($register->search($this->deliverer, $row, ''))->toBe([])
        ->and($register->describe($this->deliverer, $row, $inTheirCity->id))->toBeNull();
});

test('without the inventory right nothing is on offer, the search is empty and a forced id is refused', function () {
    $deliverer = bridgeUser($this->city, ['checklists.deliver', 'checklists.view-own', 'inventory.view-city']);
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $deliverer);
    $register = app(EquipmentRegister::class);

    expect($register->offeredFor($deliverer, [$row]))->toBe([])
        ->and($register->search($deliverer, $row, ''))->toBe([])
        ->and($register->describe($deliverer, $row, $asset->id))->toBeNull();

    $this->actingAs($deliverer);

    expect(fn () => app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $deliverer->employee_id, null, null, $asset->id))
        ->toThrow(DomainException::class);

    expect($row->fresh()->delivered_status)->toBe('pending')
        ->and(Custody::query()->count())->toBe(0);

    $this->actingAs($deliverer)->get(route('hr.checklists.pending-delivers'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="pick-device-'.$row->id.'"');
});

test('the search offers the category named by the item, whichever way it is spelled', function (string $itemName) {
    $laptop = bridgeAsset($this->city, $this->laptops, ['asset_tag' => 'BR-LAP-1']);
    $phone = bridgeAsset($this->city, $this->phones, ['asset_tag' => 'BR-PHO-1']);
    $item = ChecklistItem::query()->create(['name' => $itemName, 'order' => 2]);
    $row = bridgeChecklist($this->holder, $item, $this->deliverer);
    $register = app(EquipmentRegister::class);

    $tags = array_column($register->search($this->deliverer, $row, ''), 'tag');

    expect($tags)->toBe(['BR-LAP-1'])
        ->and($register->describe($this->deliverer, $row, $laptop->id))->not->toBeNull()
        ->and($register->describe($this->deliverer, $row, $phone->id))->toBeNull();
})->with(['english name' => ' laptop ', 'arabic name' => 'حاسوب محمول', 'slug' => 'LAPTOP']);

test('with no matching category every in-stock asset of the city is offered, and never another city or another status', function () {
    $laptop = bridgeAsset($this->city, $this->laptops, ['asset_tag' => 'BR-ALL-1']);
    $phone = bridgeAsset($this->city, $this->phones, ['asset_tag' => 'BR-ALL-2']);
    bridgeAsset($this->otherCity, $this->laptops, ['asset_tag' => 'BR-FAR-1']);
    $broken = bridgeAsset($this->city, $this->laptops, ['asset_tag' => 'BR-BROKEN-1']);
    Activity::withoutRecording(fn () => $broken->forceFill(['status' => AssetStatus::Broken])->save());
    Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inUse()->create(['asset_tag' => 'BR-USED-1', 'category_id' => $this->laptops->id]));

    $item = ChecklistItem::query()->create(['name' => 'Something unusual', 'order' => 3]);
    $row = bridgeChecklist($this->holder, $item, $this->deliverer);
    $register = app(EquipmentRegister::class);

    expect(array_column($register->search($this->deliverer, $row, ''), 'tag'))->toBe(['BR-ALL-1', 'BR-ALL-2'])
        ->and(array_column($register->search($this->deliverer, $row, 'ALL-2'), 'tag'))->toBe(['BR-ALL-2'])
        ->and($register->offeredFor($this->deliverer, [$row]))->toBe([$row->id]);

    $result = $register->search($this->deliverer, $row, 'ALL-1')[0];
    expect($result)->toHaveKeys(['id', 'tag', 'label'])->and($result['id'])->toBe($laptop->id)->and($phone->id)->not->toBe($laptop->id);
});

test('a search never returns more than twenty devices', function () {
    foreach (range(1, 23) as $number) {
        bridgeAsset($this->city, $this->laptops, ['asset_tag' => 'BR-MANY-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT)]);
    }

    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    expect(app(EquipmentRegister::class)->search($this->deliverer, $row, 'BR-MANY'))->toHaveCount(20);
});

test('the picker answers 404 for a line that is not my pending delivery', function () {
    $someoneElse = bridgeUser($this->city, ['checklists.deliver', 'inventory.view-city', 'inventory.assign']);
    $theirs = bridgeChecklist($this->holder, $this->item, $someoneElse);
    $delivered = bridgeChecklist($this->holder, $this->item, $this->deliverer);
    $delivered->update(['delivered_status' => 'delivered']);
    $asset = bridgeAsset($this->city, $this->laptops);
    $fresh = fn () => Livewire::actingAs($this->deliverer)->test('hr::checklists.index');

    $fresh()->call('openDevicePicker', $theirs->id)->assertNotFound();
    $fresh()->call('openDevicePicker', $delivered->id)->assertNotFound();
    $fresh()->call('openDevicePicker', 987654)->assertNotFound();
    $fresh()->call('chooseDevice', $asset->id)->assertNotFound();
    $fresh()->call('clearDevice', $theirs->id)->assertNotFound();
});

test('the picker lists the devices on offer and choosing one shows it on the row', function () {
    $asset = bridgeAsset($this->city, $this->laptops, ['asset_tag' => 'BR-PICK-1', 'brand' => 'Lenovo', 'model' => 'T14']);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $page = Livewire::actingAs($this->deliverer)->test('hr::checklists.index')
        ->call('openDevicePicker', $row->id)
        ->assertSet('showDeviceModal', true)
        ->assertSet('deviceChecklistId', $row->id)
        ->set('deviceSearch', 'PICK');

    expect(array_column($page->instance()->deviceResults, 'tag'))->toBe(['BR-PICK-1']);

    $page->call('chooseDevice', $asset->id)
        ->assertSet('showDeviceModal', false)
        ->assertHasNoErrors();

    expect($page->instance()->devices)->toBe([$row->id => $asset->id]);

    $page->call('clearDevice', $row->id);

    expect($page->instance()->devices)->toBe([]);
});

test('the deliver list offers the picker on the rows that can take a device', function () {
    bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer)->get(route('hr.checklists.pending-delivers'))
        ->assertOk()
        ->assertSeeHtml('data-test="pick-device-'.$row->id.'"');
});

test('receiving the line takes the device back to the store and closes the custody', function () {
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);
    bridgeDeliverAndAskReturn($row, $asset, $this->deliverer, $this->receiver, $this->holder);

    $this->actingAs($this->receiver);
    app(ChecklistWorkflow::class)->markReceived($row->id, (int) $this->receiver->employee_id, null);

    $custody = Custody::query()->where('checklist_id', $row->id)->sole();

    expect($custody->returned_at)->not->toBeNull()
        ->and($custody->received_by)->toBe($this->receiver->id)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock)
        ->and($asset->fresh()->holder_type)->toBe(HolderType::Store)
        ->and($asset->fresh()->employee_id)->toBeNull()
        ->and($row->fresh()->returned_status)->toBe('received');
});

test('a receiver without the inventory right is refused with a message and nothing is written', function () {
    $plain = bridgeUser($this->city, ['checklists.receive', 'checklists.view-own']);
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);
    bridgeDeliverAndAskReturn($row, $asset, $this->deliverer, $plain, $this->holder);

    Livewire::actingAs($plain)->test('hr::checklists.index')
        ->call('markReceived', $row->id)
        ->assertHasErrors('delivery');

    expect($row->fresh()->returned_status)->toBe('pending')
        ->and(Custody::query()->where('checklist_id', $row->id)->sole()->isOpen())->toBeTrue()
        ->and($asset->fresh()->status)->toBe(AssetStatus::InUse);
});

test('receiving after IT already took the device back completes normally', function () {
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);
    bridgeDeliverAndAskReturn($row, $asset, $this->deliverer, $this->receiver, $this->holder);

    $this->actingAs($this->receiver);
    app(ReturnAsset::class)->handle(Custody::query()->where('checklist_id', $row->id)->sole(), $asset->fresh()->condition);

    app(ChecklistWorkflow::class)->markReceived($row->id, (int) $this->receiver->employee_id, null);

    expect($row->fresh()->returned_status)->toBe('received')
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock)
        ->and(Custody::query()->where('checklist_id', $row->id)->count())->toBe(1);
});

test('a line without a device behaves as before and touches no inventory table', function () {
    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer);
    app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, null);
    app(ChecklistWorkflow::class)->initiateReturn($row->id, $this->holder, (int) $this->receiver->employee_id);

    $this->actingAs($this->receiver);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    app(ChecklistWorkflow::class)->markReceived($row->id, (int) $this->receiver->employee_id, null);
    $inventoryStatements = collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'inventory_'))->all();

    expect($inventoryStatements)->toBe([])
        ->and($row->fresh()->asset_id)->toBeNull()
        ->and($row->fresh()->returned_status)->toBe('received')
        ->and(Custody::query()->count())->toBe(0)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('with the contract unbound Hr works as today and offers no device', function () {
    app()->offsetUnset(EquipmentRegister::class);
    expect(app()->bound(EquipmentRegister::class))->toBeFalse();

    $asset = bridgeAsset($this->city, $this->laptops);
    $row = bridgeChecklist($this->holder, $this->item, $this->deliverer);

    $this->actingAs($this->deliverer)->get(route('hr.checklists.pending-delivers'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="pick-device-'.$row->id.'"');

    app(ChecklistWorkflow::class)->markDelivered($row->id, (int) $this->deliverer->employee_id, null, null, $asset->id);
    app(ChecklistWorkflow::class)->initiateReturn($row->id, $this->holder, (int) $this->receiver->employee_id);

    $this->actingAs($this->receiver);
    app(ChecklistWorkflow::class)->markReceived($row->id, (int) $this->receiver->employee_id, null);

    expect($row->fresh()->delivered_status)->toBe('delivered')
        ->and($row->fresh()->asset_id)->toBeNull()
        ->and($row->fresh()->returned_status)->toBe('received')
        ->and(Custody::query()->count())->toBe(0)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('the deliver list costs the same number of queries with two rows and with eight', function () {
    bridgeAsset($this->city, $this->laptops);
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->deliverer)->get(route('hr.checklists.pending-delivers'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    foreach (range(1, 2) as $_) {
        bridgeChecklist(Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id])), $this->item, $this->deliverer);
    }

    $countQueries();
    $few = $countQueries();

    foreach (range(1, 6) as $_) {
        bridgeChecklist(Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id])), $this->item, $this->deliverer);
    }

    expect($countQueries())->toBe($few);
});

test('the column, its index and its foreign key exist under their names', function () {
    expect(Schema::hasColumn('checklists', 'asset_id'))->toBeTrue()
        ->and(collect(Schema::getIndexes('checklists'))->pluck('name')->all())->toContain('inv_checklists_asset_id_idx');

    $foreignKey = collect(Schema::getForeignKeys('checklists'))->firstWhere('name', 'inv_checklists_asset_id_fk');

    expect($foreignKey)->not->toBeNull()
        ->and($foreignKey['foreign_table'])->toBe('inventory_assets')
        ->and($foreignKey['on_delete'])->toBe('set null');
});
