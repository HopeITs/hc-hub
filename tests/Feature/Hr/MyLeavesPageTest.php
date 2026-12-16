<?php

use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\Position;
use Spatie\Permission\Models\Permission;

/*
| My leaves drawn as hc-hr's page: balance cards, status tabs with counts, the
| requests table (search, filters, sort, rows per page), row clicks, the
| details dialog, the result of a send and cancelling an accepted leave.
| "Today" is Wednesday 2026-10-21.
*/

beforeEach(function () {
    $this->travelTo('2026-10-21 10:00:00');
    Notification::fake();

    LeaveType::query()->find(LeaveTypeCases::Annual) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::Annual]);
    LeaveType::query()->find(LeaveTypeCases::FullSick) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::FullSick, 'base_days' => 5]);
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $city = City::factory()->create();
    $place = ['city_id' => $city->id, 'program_id' => Program::factory()->unassigned()->create()->id, 'department_id' => Department::factory()->create()->id];
    $managerPosition = Position::factory()->create($place);
    $managerEmployee = Employee::factory()->create(['city_id' => $city->id]);
    Contract::factory()->for($managerEmployee)->create(['position_id' => $managerPosition->id, 'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);

    $this->employee = Employee::factory()->create(['city_id' => $city->id]);
    $contract = Contract::factory()->for($this->employee)->create([
        'position_id' => Position::factory()->create($place + ['direct_manager_id' => $managerPosition->id])->id,
        'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'weekly_hours' => 40, 'is_active' => true,
    ]);
    $this->balance = LeaveBalance::factory()->for($contract)->create(['type_id' => LeaveTypeCases::Annual, 'deserved' => 176, 'used' => 16]);
    $this->sickBalance = LeaveBalance::factory()->for($contract)->create(['type_id' => LeaveTypeCases::FullSick, 'deserved' => 40]);

    $this->user = User::factory()->create(['employee_id' => $this->employee->id]);
    $this->user->givePermissionTo(
        Permission::findOrCreate('leaves.view-own', 'web'),
        Permission::findOrCreate('leaves.create', 'web'),
        Permission::findOrCreate('leaves.update', 'web'),
    );
    $this->user = $this->user->fresh();

    $this->pending = LeaveRequest::factory()->create([
        'leave_balance_id' => $this->balance->id, 'type' => 'day', 'status' => LeaveRequestStatus::Pending->value,
        'start_at' => '2026-11-03 00:00:00', 'end_at' => '2026-11-03 00:00:00', 'reason' => 'Family visit.',
    ]);
    $this->accepted = LeaveRequest::factory()->create([
        'leave_balance_id' => $this->balance->id, 'type' => 'day', 'status' => LeaveRequestStatus::Accepted->value,
        'start_at' => '2026-11-10 00:00:00', 'end_at' => '2026-11-11 00:00:00', 'reason' => 'Rest.', 'hr_approved' => true,
    ]);

    $this->page = fn () => Livewire::actingAs($this->user)->test('hr::leave.index');
});

test('the page shows the annual card, folds untouched balances and counts each tab', function () {
    $page = ($this->page)()
        ->assertSeeHtml('data-balance="'.$this->balance->id.'"')
        ->assertSeeHtml('data-balance-days-left')
        ->assertSeeHtml('data-other-balance')
        ->assertSeeHtml('data-test="toggle-other-balances"')
        ->assertSeeHtml('data-test="new-leave-request"');

    expect($page->get('counts'))->toBe(['all' => 2, 'pending' => 1, 'accepted' => 1, 'rejected' => 0, 'cancelled' => 0]);

    $page->call('setActiveTab', 'accepted')->assertSet('tab', 'accepted');
    expect($page->get('requests')->pluck('id')->all())->toBe([$this->accepted->id]);
});

test('search, the column filters and sorting narrow and order the table', function () {
    LeaveRequest::factory()->create([
        'leave_balance_id' => $this->sickBalance->id, 'type' => 'day', 'status' => LeaveRequestStatus::Pending->value,
        'start_at' => '2026-12-01 00:00:00', 'end_at' => '2026-12-01 00:00:00', 'reason' => 'Flu.',
    ]);
    $sickName = (string) LeaveType::query()->find(LeaveTypeCases::FullSick)->name;

    $page = ($this->page)();
    expect($page->get('requests')->total())->toBe(3);

    $page->set('search.type', (string) LeaveTypeCases::Annual);
    expect($page->get('requests')->pluck('id')->sort()->values()->all())->toBe([$this->pending->id, $this->accepted->id]);

    $page->set('search', [])->set('globalSearch', $sickName);
    expect($page->get('requests')->total())->toBe(1);

    $page->set('globalSearch', '')->call('sort', 'start');
    expect($page->get('requests')->pluck('id')->first())->toBe($this->pending->id);

    $page->call('sort', 'start');
    expect($page->get('sortDirection'))->toBe('desc')
        ->and($page->get('requests')->pluck('id')->last())->toBe($this->pending->id);

    $page->set('perPage', 7)->assertSet('perPage', 15);
});

test('a filter that matches nothing offers to clear it', function () {
    ($this->page)()
        ->set('globalSearch', 'no such leave')
        ->assertSee(__('hr_leave.my.empty.filtered_title'))
        ->call('clearAllFilters')
        ->assertSet('globalSearch', '')
        ->assertSet('tab', 'all');
});

test('a pending row opens the form only for someone who may edit it', function () {
    ($this->page)()
        ->assertSeeHtml('wire:click="openEditForm('.$this->pending->id.')"')
        ->assertSeeHtml('wire:click="openDetails('.$this->accepted->id.')"');

    $this->user->revokePermissionTo('leaves.update');

    Livewire::actingAs($this->user->fresh())->test('hr::leave.index')
        ->assertDontSeeHtml('openEditForm('.$this->pending->id.')')
        ->assertDontSeeHtml('data-leave-edit="'.$this->pending->id.'"');
});

test('the details dialog shows one of the viewer\'s own requests only', function () {
    ($this->page)()
        ->call('openDetails', $this->accepted->id)
        ->assertSet('detailsModal', true)
        ->assertSeeHtml('data-leave-details-body="'.$this->accepted->id.'"')
        ->assertSeeHtml('data-leave-next-step')
        ->call('closeDetails')
        ->assertSet('detailsModal', false);

    $someoneElse = LeaveRequest::factory()->create(['status' => LeaveRequestStatus::Pending->value]);

    ($this->page)()->call('openDetails', $someoneElse->id)->assertNotFound();
});

test('a sent request stays in the result panel with its next step', function () {
    ($this->page)()
        ->call('openRequestForm')
        ->set('leaveBalanceId', (string) $this->balance->id)
        ->set('startAt', '2026-11-17')
        ->set('endAt', '2026-11-17')
        ->set('reason', 'Family visit out of town.')
        ->call('reviewRequest')
        ->call('saveRequest')
        ->assertHasNoErrors()
        ->assertSet('submittedKind', 'sent')
        ->assertSeeHtml('data-leave-submitted-result')
        ->assertSee(__('hr_leave.my.sent_title'));

    expect(LeaveRequest::query()->count())->toBe(3);
});

test('an accepted leave that has not started can be cancelled from its row', function () {
    ($this->page)()
        ->assertSeeHtml('data-leave-cancel="'.$this->accepted->id.'"')
        ->call('confirmCancel', $this->accepted->id)
        ->assertSet('showCancelModal', true)
        ->call('cancelLeave')
        ->assertSet('showCancelModal', false);

    expect($this->accepted->fresh()->status)->toBe(LeaveRequestStatus::Cancelled->value);
});
