<?php

use App\Models\UserNotification;
use App\Notifications\AppNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Contracts\ActivateEmployeeForContract;
use Modules\Hr\Actions\Leave\DecideLeaveRequest;
use Modules\Hr\Actions\Leave\SaveLeaveRequest;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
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
use Modules\Hr\Support\Access\OrgRoleSync;
use Modules\Hr\Support\Leave\LeaveRequestReview;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| hc-hr "Positions carry their work" (ported 2026-12-13): a manager's named
| alternative is told they cover and gets a copy of what waits on the
| manager while away; a newcomer inherits the seat's raised roles; a hire's
| account opens on the day the contract starts. "Today" is Wednesday
| 2026-10-21; 3 Nov 2026 is a Tuesday.
*/

beforeEach(function () {
    $this->travelTo('2026-10-21 10:00:00');

    LeaveType::query()->find(LeaveTypeCases::Annual) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::Annual]);
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $city = City::factory()->create();
    $this->place = ['city_id' => $city->id, 'program_id' => Program::factory()->unassigned()->create()->id, 'department_id' => Department::factory()->create()->id];

    $this->staff = function (array $position = []): array {
        $employee = Employee::factory()->create(['city_id' => $this->place['city_id']]);
        $contract = Contract::factory()->for($employee)->create([
            'position_id' => Position::factory()->create($this->place + $position)->id,
            'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'weekly_hours' => 40, 'is_active' => true,
        ]);

        return [$employee, $contract, User::factory()->create(['employee_id' => $employee->id])];
    };

    [$this->managerEmployee, $this->managerContract, $this->manager] = ($this->staff)();
    [$this->employee, $contract, $this->requester] = ($this->staff)(['direct_manager_id' => $this->managerContract->position_id]);
    [$this->cover, , $this->coverUser] = ($this->staff)();

    $this->balance = LeaveBalance::factory()->for($contract)->create(['type_id' => LeaveTypeCases::Annual, 'deserved' => 160]);
    $this->requester->givePermissionTo(Permission::findOrCreate('leaves.view-own', 'web'), Permission::findOrCreate('leaves.create', 'web'));
    $this->requester = $this->requester->fresh();

    $this->request = fn (?int $alternativeId, string $date = '2026-11-03'): LeaveRequest => app(SaveLeaveRequest::class)->create($this->requester, null, [
        'type' => 'day', 'leave_balance_id' => $this->balance->id, 'start_at' => $date, 'end_at' => $date,
        'reason' => 'Family visit out of town.', 'alternative_employee' => $alternativeId,
    ]);
    // Only leave notices: setting up the people sends unrelated account notices too.
    $this->leaveNotices = fn (User $user) => UserNotification::query()->where('notifiable_id', $user->id)->get()
        ->filter(fn (UserNotification $notice): bool => str_starts_with((string) ($notice->data['key'] ?? ''), 'hr_leave.'))->values();
    $this->keysSentTo = fn (User $user): array => Notification::sent($user, AppNotification::class)
        ->map(fn (AppNotification $notification): string => $notification->payload->key)->all();
});

test('the named alternative is told once when the leave is accepted, and released when it is cancelled', function () {
    Notification::fake();
    $leave = ($this->request)($this->cover->id);

    app(DecideLeaveRequest::class)->handle($this->manager, $leave->id, LeaveRequestStatus::Accepted->value, null, (string) $this->cover->id);
    app(LeaveRequestReview::class)->cancel($leave->id, $this->requester);

    expect(($this->keysSentTo)($this->coverUser))->toBe([
        'hr_leave.notifications.cover_named',
        'hr_leave.notifications.cover_released_cancelled',
    ]);
});

test('while a manager is on leave, the alternative they named gets a copy of a request waiting on them', function () {
    $managerBalance = LeaveBalance::factory()->for($this->managerContract)->create(['type_id' => LeaveTypeCases::Annual, 'deserved' => 160]);
    LeaveRequest::query()->forceCreate([
        'leave_balance_id' => $managerBalance->id, 'type' => 'day', 'start_at' => '2026-10-20 00:00:00', 'end_at' => '2026-10-23 00:00:00',
        'status' => LeaveRequestStatus::Accepted->value, 'alternative_employee_id' => $this->cover->id, 'reason' => 'Away.',
    ]);

    ($this->request)(null);

    $copy = ($this->leaveNotices)($this->coverUser)->sole();
    expect($copy->data['key'])->toBe('hr_leave.notifications.cover_copy')
        ->and($copy->data['link'])->toBe([])
        ->and(($this->leaveNotices)($this->manager)->first()?->data['key'])->toBe('hr_leave.notifications.new_request');
});

test('a manager who is at work sends no copy to anyone', function () {
    ($this->request)(null);

    expect(($this->leaveNotices)($this->coverUser))->toBeEmpty();
});

test('the decision dialog says when the requester covers for a colleague away on the same dates', function () {
    // The requester is the named alternative of the manager, away on 3 Nov.
    $managerBalance = LeaveBalance::factory()->for($this->managerContract)->create(['type_id' => LeaveTypeCases::Annual, 'deserved' => 160]);
    LeaveRequest::query()->forceCreate([
        'leave_balance_id' => $managerBalance->id, 'type' => 'day', 'start_at' => '2026-11-03 00:00:00', 'end_at' => '2026-11-03 00:00:00',
        'status' => LeaveRequestStatus::Accepted->value, 'alternative_employee_id' => $this->employee->id, 'reason' => 'Away.',
    ]);
    $leave = ($this->request)(null);

    Livewire::actingAs($this->manager)->test('hr::leave.show', ['leaveRequest' => $leave->id])
        ->call('openDecide', 'accept')
        ->assertSeeHtml('data-cover-duty')
        ->assertSee(__('hr_leave.cover_duty.line', ['name' => $this->managerEmployee->name, 'status' => __('hr_leave.status.accepted'), 'from' => '03-11', 'to' => '03-11']));
});

test('whoever takes over a position inherits the raised roles its last holder had, but never super-admin', function () {
    Role::findOrCreate('employee', 'web');
    Role::findOrCreate('HR-TST', 'web');
    Role::findOrCreate('super-admin', 'web');

    $leaver = Employee::factory()->create(['city_id' => $this->place['city_id'], 'is_active' => false]);
    $position = Position::factory()->create($this->place);
    Contract::factory()->for($leaver)->create(['position_id' => $position->id, 'contract_type_id' => 1, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false]);
    User::factory()->create(['employee_id' => $leaver->id])->assignRole('HR-TST', 'super-admin');

    $newcomer = Employee::factory()->create(['city_id' => $this->place['city_id']]);
    Contract::factory()->for($newcomer)->create(['position_id' => $position->id, 'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
    $user = User::factory()->create(['employee_id' => $newcomer->id]);

    $changes = app(OrgRoleSync::class)->syncUser($user->fresh(), notify: false);

    expect($changes['inherited'])->toBe(['HR-TST'])
        ->and($user->fresh()->hasRole('HR-TST'))->toBeTrue()
        ->and($user->fresh()->hasRole('super-admin'))->toBeFalse();

    // Once per contract: a role HR later takes away by hand is not given back.
    $user->removeRole('HR-TST');
    expect(app(OrgRoleSync::class)->syncUser($user->fresh(), notify: false)['inherited'])->toBe([]);
});

test('a hire account opens on the day the contract starts, not before', function () {
    $employee = Employee::factory()->create(['is_active' => true, 'username' => 'Lina.Saleh']);
    $later = Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true, 'start_date' => '2026-11-01', 'end_date' => '2027-10-31']);

    expect(app(ActivateEmployeeForContract::class)->openAccountOnStart($later))->toBe(ActivateEmployeeForContract::NONE)
        ->and(User::query()->where('employee_id', $employee->id)->exists())->toBeFalse();

    $this->travelTo('2026-11-01 07:00:00');

    expect(app(ActivateEmployeeForContract::class)->openAccountOnStart($later->fresh()))->toBe(ActivateEmployeeForContract::ACCOUNT_CREATED)
        ->and(User::query()->where('employee_id', $employee->id)->exists())->toBeTrue();
});
