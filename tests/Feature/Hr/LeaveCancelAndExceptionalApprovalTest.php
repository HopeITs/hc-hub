<?php

use App\Notifications\AppNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Leave\DecideLeaveRequest;
use Modules\Hr\Console\SendLeaveDecisionRemindersCommand;
use Modules\Hr\Console\SendLeaveReviewDigestCommand;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Inbox\WorkInbox;
use Modules\Hr\Support\Leave\LeaveDecisionAuthority;
use Modules\Hr\Support\Leave\LeaveRequestReview;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| HR-027 (cancel an accepted leave before it starts, delete only pending), T1
| (exceptional leave: the manager approves, then HR), T2 (overdue escalation
| to city HR) and T3 (review backlog: stale tag and the weekly digest).
| "Today" is Wednesday 2026-10-21.
*/

beforeEach(function () {
    HrAccess::flush();
    $this->travelTo('2026-10-21 10:00:00');
    Notification::fake();

    LeaveType::query()->find(LeaveTypeCases::Annual) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::Annual]);
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);
    $contractFields = ['contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'weekly_hours' => 40, 'is_active' => true];

    $city = City::factory()->create();
    $managerPosition = Position::factory()->create(['city_id' => $city->id]);
    $managerEmployee = Employee::factory()->create(['city_id' => $city->id]);
    Contract::factory()->for($managerEmployee)->for($managerPosition)->create($contractFields);
    $this->manager = User::factory()->create(['employee_id' => $managerEmployee->id])->fresh();

    $this->hr = User::factory()->role('HR-'.strtoupper($city->slug))->create();
    $this->hr->givePermissionTo(collect(['leaves.view', 'leaves.decide', 'leaves.review', 'leaves.update'])->map(fn (string $name) => Permission::findOrCreate($name, 'web')));
    $this->hr = $this->hr->fresh();

    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $contract = Contract::factory()->for($employee)->for(Position::factory()->create(['city_id' => $city->id, 'direct_manager_id' => $managerPosition->id]))->create($contractFields);
    $this->balance = LeaveBalance::factory()->for($contract)->create(['type_id' => LeaveTypeCases::Annual, 'deserved' => 160, 'used' => 0]);
    $this->requester = User::factory()->create(['employee_id' => $employee->id])->fresh();

    $this->leave = fn (array $attributes = []): LeaveRequest => LeaveRequest::factory()->for($this->balance)->create($attributes + [
        'status' => LeaveRequestStatus::Pending->value, 'start_at' => '2026-11-03', 'end_at' => '2026-11-03', 'is_exceptional' => false,
    ]);
    $this->decide = fn (User $actor, LeaveRequest $leave): LeaveRequest => app(DecideLeaveRequest::class)->handle($actor, $leave->id, LeaveRequestStatus::Accepted->value, null);
});

test('the employee cancels an accepted leave before it starts and gets the hours back', function () {
    $leave = ($this->decide)($this->manager, ($this->leave)());
    $used = (float) $this->balance->fresh()->used;

    expect($used)->toBeGreaterThan(0.0);

    app(LeaveRequestReview::class)->cancel($leave->id, $this->requester);

    expect((int) $leave->fresh()->status)->toBe(LeaveRequestStatus::Cancelled->value)
        ->and((float) $this->balance->fresh()->used)->toBe(0.0);
});

test('a pending or started leave cannot be cancelled, and an accepted one cannot be deleted', function () {
    $pending = ($this->leave)();
    $started = ($this->leave)(['status' => LeaveRequestStatus::Accepted->value, 'start_at' => '2026-10-20', 'end_at' => '2026-10-22']);
    $accepted = ($this->leave)(['status' => LeaveRequestStatus::Accepted->value]);

    expect($this->requester->can('cancel', $pending))->toBeFalse()
        ->and($this->requester->can('cancel', $started))->toBeFalse()
        ->and($this->requester->can('cancel', $accepted))->toBeTrue()
        ->and($this->requester->can('delete', $accepted))->toBeFalse()
        ->and($this->requester->can('delete', $pending))->toBeTrue();

    expect(fn () => app(LeaveRequestReview::class)->cancel($started->id, $this->requester))->toThrow(AuthorizationException::class);
});

test('the manager\'s approval of an exceptional leave waits for HR, who then accepts it', function () {
    $leave = ($this->decide)($this->manager, ($this->leave)(['is_exceptional' => true]));

    expect((int) $leave->fresh()->status)->toBe(LeaveRequestStatus::Pending->value)
        ->and($leave->fresh()->awaitsHrApproval())->toBeTrue()
        ->and((float) $this->balance->fresh()->used)->toBe(0.0)
        ->and(app(LeaveDecisionAuthority::class)->basisFor($this->manager, $leave->fresh()))->toBeNull()
        ->and(app(LeaveDecisionAuthority::class)->basisFor($this->hr, $leave->fresh()))->toBe(LeaveDecisionAuthority::HR_APPROVAL);

    $accepted = ($this->decide)($this->hr, $leave->fresh());

    expect((int) $accepted->status)->toBe(LeaveRequestStatus::Accepted->value)
        ->and($accepted->decision_basis)->toBe(LeaveDecisionAuthority::HR_APPROVAL)
        ->and((bool) $accepted->hr_approved)->toBeTrue()
        ->and((int) $accepted->manager_approved_by)->toBe((int) $this->manager->employee_id)
        ->and((float) $this->balance->fresh()->used)->toBeGreaterThan(0.0);
});

test('a leave still undecided after its first day is escalated to city HR once', function () {
    $overdue = ($this->leave)(['start_at' => '2026-10-19', 'end_at' => '2026-10-19', 'created_at' => '2026-10-15 09:00:00']);

    $this->artisan(SendLeaveDecisionRemindersCommand::class)->assertSuccessful();
    $this->artisan(SendLeaveDecisionRemindersCommand::class)->assertSuccessful();

    $escalations = Notification::sent($this->hr, AppNotification::class)
        ->filter(fn (AppNotification $notification): bool => $notification->payload->key === 'hr_leave.notifications.overdue');

    expect($escalations)->toHaveCount(1)
        ->and($overdue->fresh()->isOverdue())->toBeTrue();
});

test('decided leaves waiting for review are tagged stale after two weeks, exceptional ones first', function () {
    ($this->leave)(['status' => LeaveRequestStatus::Accepted->value, 'approved_at' => '2026-10-20 09:00:00', 'hr_approved' => false]);
    $old = ($this->leave)(['status' => LeaveRequestStatus::Accepted->value, 'approved_at' => '2026-09-01 09:00:00', 'hr_approved' => false]);
    $exceptional = ($this->leave)(['status' => LeaveRequestStatus::Accepted->value, 'approved_at' => '2026-10-20 09:00:00', 'hr_approved' => false, 'is_exceptional' => true]);
    ($this->leave)(['status' => LeaveRequestStatus::Cancelled->value, 'approved_at' => '2026-09-01 09:00:00', 'hr_approved' => false]);

    $reviews = app(WorkInbox::class)->for($this->hr)['rows']
        ->filter(fn (array $row): bool => $row['source'] === 'leave' && $row['action'] === 'review')
        ->keyBy('key');

    expect($reviews)->toHaveCount(3)
        ->and($reviews["leave:{$old->id}:review"]['stale'])->toBeTrue()
        ->and($reviews["leave:{$exceptional->id}:review"]['exceptional'])->toBeTrue()
        ->and($reviews["leave:{$exceptional->id}:review"]['stale'])->toBeFalse();
});

test('HR gets the weekly review digest once, and nothing when no review waits', function () {
    $digests = fn (User $user) => Notification::sent($user, AppNotification::class)
        ->filter(fn (AppNotification $notification): bool => $notification->payload->key === 'hr_leave.review_backlog.digest');

    $this->artisan(SendLeaveReviewDigestCommand::class)->assertSuccessful();

    expect($digests($this->hr))->toHaveCount(0);

    ($this->leave)(['status' => LeaveRequestStatus::Accepted->value, 'approved_at' => '2026-09-01 09:00:00', 'hr_approved' => false]);

    $this->artisan(SendLeaveReviewDigestCommand::class)->assertSuccessful();
    $this->travelTo('2026-10-24 10:00:00');
    $this->artisan(SendLeaveReviewDigestCommand::class)->assertSuccessful();

    expect($digests($this->hr))->toHaveCount(1)
        ->and($digests($this->hr)->first()->payload->params['count'])->toBe('1')
        ->and($digests($this->manager))->toHaveCount(0);
});
