<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\BadgeSubtype;
use Modules\Hr\Enums\BadgeType;
use Modules\Hr\Models\Badge;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\EmployeeItem;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| The employee form's Badges, Checklist, Custody items and Contracts history
| sections in HR's look (row repeaters, one save per section). They write
| through the hub's own actions and keep its authorization.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->city = City::factory()->create();
    $this->employee = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true, 'created_at' => now()->subYear()]);

    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create();
    $this->hr->givePermissionTo(...collect(['employees.update', 'badges.view', 'badges.create', 'badges.delete'])
        ->map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'))->all());
    $this->hr = $this->hr->fresh();
    HrAccess::flush();

    $this->stranger = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $this->city->id])->id])->fresh();
});

// Badges

test('the badges section lists the saved badges for HR and refuses a stranger', function () {
    Badge::factory()->for($this->employee)->create(['type' => (string) BadgeType::Reward->value, 'subtype' => BadgeSubtype::RewardThankYou->value, 'reason' => 'Winter campaign']);

    Livewire::actingAs($this->hr)->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->assertSet('rows.0.reason', 'Winter campaign')
        ->assertSeeHtml('data-test="save-badges"')
        ->assertSeeHtml('data-test="add-badge"');

    Livewire::actingAs($this->stranger)->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->assertForbidden();
});

test('a badge row is added and saved, then removed', function () {
    $component = Livewire::actingAs($this->hr)->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->call('addBadge')
        ->set('rows.0.type', (string) BadgeType::Warning->value)
        ->set('rows.0.subtype', BadgeSubtype::WarningWritten->value)
        ->set('rows.0.date', '2026-11-02')
        ->set('rows.0.reason', 'Late three times')
        ->call('save')
        ->assertHasNoErrors();

    $badge = Badge::query()->where('employee_id', $this->employee->id)->sole();
    expect($badge->reason)->toBe('Late three times')
        ->and($badge->subtype)->toBe(BadgeSubtype::WarningWritten->value);

    $component->assertSet('rows.0.id', $badge->id)->call('removeBadge', 0)->assertSet('rows', []);

    expect(Badge::query()->where('employee_id', $this->employee->id)->exists())->toBeFalse();
});

test('a badge kind with missing details shows the error under its row', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->call('addBadge')
        ->set('rows.0.type', (string) BadgeType::Reward->value)
        ->set('rows.0.subtype', BadgeSubtype::RewardFinancial->value)
        ->call('save')
        ->assertHasErrors(['rows.0.amount']);

    expect(Badge::query()->count())->toBe(0);
});

test('changing the badge type clears the kind and its details', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->call('addBadge')
        ->set('rows.0.type', (string) BadgeType::Reward->value)
        ->set('rows.0.subtype', BadgeSubtype::RewardFinancial->value)
        ->set('rows.0.amount', '50')
        ->set('rows.0.type', (string) BadgeType::Warning->value)
        ->assertSet('rows.0.subtype', '')
        ->assertSet('rows.0.amount', '');
});

test('a reader without badges.create sees the badges and no editing controls', function () {
    Badge::factory()->for($this->employee)->create(['type' => (string) BadgeType::Reward->value, 'reason' => 'Carried the launch']);
    $reader = User::factory()->role('HR-'.strtoupper($this->city->slug))->create();
    $reader->givePermissionTo(Permission::findOrCreate('badges.view', 'web'));
    HrAccess::flush();

    Livewire::actingAs($reader->fresh())->test('hr::employees.form-badges', ['employeeId' => $this->employee->id])
        ->assertSet('rows', [])
        ->assertSee('Carried the launch')
        ->assertDontSeeHtml('data-test="save-badges"')
        ->call('addBadge')
        ->assertForbidden();
});

// Checklist

test('the checklist rows save through the equipment workflow and a stranger is refused', function () {
    $item = ChecklistItem::query()->create(['name' => 'Laptop', 'order' => 99, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);
    $deliverer = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    $this->hr->forceFill(['employee_id' => $deliverer->id])->save();

    $component = Livewire::actingAs($this->hr->fresh())->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'checklist'])
        ->assertSeeHtml('data-test="save-employee-checklist"')
        ->assertSee('Laptop');

    $index = collect($component->get('rows'))->search(fn (array $row): bool => $row['item_id'] === $item->id);

    $component->set("rows.$index.is_selected", true)
        ->set("rows.$index.delivered_id", (string) $deliverer->id)
        ->call('saveChecklist')
        ->assertHasNoErrors();

    expect(Checklist::query()->where('employee_id', $this->employee->id)->where('item_id', $item->id)->value('delivered_id'))->toBe($deliverer->id);

    Livewire::actingAs($this->stranger)->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'checklist'])
        ->assertForbidden();
});

test('a ticked checklist row with nobody to hand it over shows the error under it', function () {
    $item = ChecklistItem::query()->create(['name' => 'Phone', 'order' => 99, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);

    $component = Livewire::actingAs($this->hr)->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'checklist']);
    $index = collect($component->get('rows'))->search(fn (array $row): bool => $row['item_id'] === $item->id);

    $component->set("rows.$index.is_selected", true)
        ->set("rows.$index.delivered_id", '')
        ->call('saveChecklist')
        ->assertHasErrors(["rows.$index.delivered_id"]);
});

// Custody items

test('personal items are added, saved, validated and removed as rows', function () {
    $component = Livewire::actingAs($this->hr)->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'items'])
        ->assertSeeHtml('data-test="no-custody"')
        ->call('addItem')
        ->call('saveItems')
        ->assertHasErrors(['itemRows.0.item']);

    $component->set('itemRows.0.item', 'Laptop')->set('itemRows.0.serial_number', 'SN-1')
        ->call('saveItems')
        ->assertHasNoErrors();

    $saved = EmployeeItem::query()->where('employee_id', $this->employee->id)->sole();
    expect($saved->item)->toBe('Laptop')->and($saved->serial_number)->toBe('SN-1');

    $component->assertSet('itemRows.0.id', $saved->id)->call('removeItem', 0)->assertSet('itemRows', []);

    expect(EmployeeItem::query()->where('employee_id', $this->employee->id)->exists())->toBeFalse();
});

test('the custody table shows what was handed to the employee', function () {
    $item = ChecklistItem::query()->create(['name' => 'Router', 'order' => 99, 'onboarding_group' => ChecklistItem::GROUP_ELECTRONICS]);
    Checklist::query()->create(['item_id' => $item->id, 'employee_id' => $this->employee->id, 'delivered_id' => $this->employee->id, 'delivered_status' => 'delivered', 'delivered_at' => now()]);

    Livewire::actingAs($this->hr)->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'items'])
        ->assertSee('Router')
        ->assertSeeHtml('data-checklist-status="delivered"');
});

test('an unknown kind is not found', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.form-equipment', ['employeeId' => $this->employee->id, 'kind' => 'other'])
        ->assertNotFound();
});

// Contracts history

test('the contracts history lists every contract for HR and refuses a colleague', function () {
    $position = Position::factory()->create(['city_id' => $this->city->id, 'title_en' => 'Field Coordinator']);
    Contract::factory()->create(['employee_id' => $this->employee->id, 'position_id' => $position->id, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => true]);

    Livewire::actingAs($this->hr)->test('hr::employees.form-contracts', ['employeeId' => $this->employee->id])
        ->assertSee('Field Coordinator')
        ->assertDontSeeHtml('data-test="no-contracts"');

    Livewire::actingAs($this->stranger)->test('hr::employees.form-contracts', ['employeeId' => $this->employee->id])
        ->assertForbidden();
});

test('an employee without contracts reads the empty message', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.form-contracts', ['employeeId' => $this->employee->id])
        ->assertSeeHtml('data-test="no-contracts"');
});
