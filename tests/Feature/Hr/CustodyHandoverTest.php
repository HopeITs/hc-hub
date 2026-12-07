<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Checklists\ChecklistWorkflow;
use Spatie\Permission\Models\Permission;

/*
| Custody: an item is issued (delivered) to an employee by its deliverer and
| taken back (received) by the nominated receiver. Both pages are gated by
| checklists.deliver / checklists.receive.
*/

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->item = ChecklistItem::query()->updateOrCreate(['name' => 'Laptop'], ['order' => 1]);
    $this->holder = Employee::factory()->create(['city_id' => $this->city->id]);

    $this->withPermission = function (string $permission): User {
        $employee = Employee::factory()->create(['city_id' => $this->city->id]);
        $user = userWithRole('Team Member', $employee->id);
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'), Permission::findOrCreate('checklists.view-own', 'web'));

        return $user->fresh();
    };
});

test('the deliverer issues an item and the receiver takes it back', function () {
    $deliverer = ($this->withPermission)('checklists.deliver');
    $receiver = ($this->withPermission)('checklists.receive');

    $row = Checklist::query()->create(['item_id' => $this->item->id, 'employee_id' => $this->holder->id, 'delivered_id' => $deliverer->employee_id, 'delivered_status' => 'pending']);

    Livewire::actingAs($deliverer)->test('hr::checklists.index')->call('markDelivered', $row->id);

    expect($row->fresh()->delivered_status)->toBe('delivered');

    app(ChecklistWorkflow::class)->initiateReturn($row->id, $this->holder, (int) $receiver->employee_id);

    Livewire::actingAs($receiver)->test('hr::checklists.index')->call('markReceived', $row->id);

    expect($row->fresh()->returned_status)->toBe('received');
});

test('without checklists.deliver or checklists.receive the actions are refused', function () {
    $plain = userWithRole('Team Member', Employee::factory()->create(['city_id' => $this->city->id])->id);
    $plain->givePermissionTo(Permission::findOrCreate('checklists.view-own', 'web'));
    $plain = $plain->fresh();
    $row = Checklist::query()->create(['item_id' => $this->item->id, 'employee_id' => $this->holder->id, 'delivered_id' => $plain->employee_id, 'delivered_status' => 'pending']);

    $this->actingAs($plain)->get(route('hr.checklists.pending-returns'))->assertForbidden();

    Livewire::actingAs($plain)->test('hr::checklists.index')->call('markReceived', $row->id)->assertForbidden();

    expect($row->fresh()->delivered_status)->toBe('pending');
});

test('a deliverer cannot issue an item assigned to someone else', function () {
    $deliverer = ($this->withPermission)('checklists.deliver');
    $row = Checklist::query()->create(['item_id' => $this->item->id, 'employee_id' => $this->holder->id, 'delivered_id' => $this->holder->id, 'delivered_status' => 'pending']);

    try {
        Livewire::actingAs($deliverer)->test('hr::checklists.index')->call('markDelivered', $row->id);
    } catch (Throwable) {
    }

    expect($row->fresh()->delivered_status)->toBe('pending');
});
