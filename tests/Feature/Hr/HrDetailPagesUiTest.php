<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Spatie\Permission\Models\Permission;

/*
| Contract and leave detail pages (UI 4.8): one primary and at most two secondary
| actions in the header, the rest in the More menu with destructive items last;
| the leave request reads on panels; the employee form asks before it is left.
*/

beforeEach(function () {
    $this->hr = User::factory()->role('HR-SYR')->create();
    $this->hr->givePermissionTo(...array_map(
        fn (string $name) => Permission::findOrCreate($name, 'web'),
        ['contracts.view', 'contracts.update', 'contracts.renew', 'contracts.delete', 'contracts.export', 'leaves.update', 'leaves.delete', 'leaves.review'],
    ));
    $this->hr = $this->hr->fresh();
});

test('the contract header keeps print, amendments, terminate and delete in the More menu', function () {
    $contract = Contract::factory()->create(['is_active' => true, 'start_date' => '2026-01-01', 'end_date' => '2027-12-31']);

    $html = Livewire::actingAs($this->hr)->test('hr::contracts.show', ['contract' => $contract])->html();

    expect($html)->toContain('data-action-menu');

    foreach (['print-contract', 'print-contract-legal', 'contract-amendments', 'terminate-contract', 'delete-contract'] as $item) {
        expect(strpos($html, 'data-action-menu'))->toBeLessThan(strpos($html, 'data-test="'.$item.'"'), "{$item} is not in the menu");
    }

    expect(strpos($html, 'data-test="terminate-contract"'))->toBeLessThan(strpos($html, 'data-test="delete-contract"'));
});

test('the leave request page shows its details and notes on panels with the reviewer actions in the header', function () {
    $balance = LeaveBalance::factory()->for(Contract::factory()->for(Employee::factory()->create())->create(['is_active' => true]))->create();
    $leave = LeaveRequest::factory()->for($balance)->create(['status' => LeaveRequestStatus::Accepted->value]);

    $html = Livewire::actingAs($this->hr)->test('hr::leave.show', ['leaveRequest' => $leave->id])->html();

    expect($html)->toContain('data-panel')
        ->toContain('data-section="leave-details"')
        ->toContain('data-section="leave-notes"')
        ->toContain('data-action-menu')
        ->toContain('data-test="review-leave"')
        ->toContain('data-test="object-leave"')
        ->not->toContain('data-section-body');

    foreach (['review-leave', 'object-leave'] as $action) {
        expect(strpos($html, 'data-test="'.$action.'"'))->toBeLessThan(strpos($html, 'data-action-menu'), "{$action} is hidden in the menu");
    }
});

test('the reviewer actions stay hidden from someone who cannot review', function () {
    $balance = LeaveBalance::factory()->for(Contract::factory()->for(Employee::factory()->create())->create(['is_active' => true]))->create();
    $leave = LeaveRequest::factory()->for($balance)->create(['status' => LeaveRequestStatus::Accepted->value]);
    $this->hr->revokePermissionTo('leaves.review');

    Livewire::actingAs($this->hr->fresh())->test('hr::leave.show', ['leaveRequest' => $leave->id])
        ->assertDontSeeHtml('data-test="review-leave"')
        ->assertDontSeeHtml('data-test="object-leave"');
});

test('the employee form is guarded on what the form holds', function () {
    $this->hr->givePermissionTo(Permission::findOrCreate('employees.create', 'web'));

    Livewire::actingAs($this->hr->fresh())->test('hr::employees.form')
        ->assertSeeHtml('data-unsaved-guard');
});
