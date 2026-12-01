<?php

use App\Models\Role;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\UserRoleSuspension;
use Modules\Hr\Support\Access\OrgRoleSync;
use Modules\Hr\Support\Journeys\Notifications\JourneyNotice;

/*
| OrgRoleSync keeps the HR roles that follow from the org chart and the contracts in step
| (hc-hr 02332009): `employee` for every active employee, HR `manager` for whoever leads a
| staffed position, and HR raised roles stood down while there is no running contract. Users
| and roles are shared with Tracking, so Tracking roles must come through untouched.
*/

beforeEach(function () {
    Notification::fake();

    foreach (['employee', 'manager', 'general-manager', 'super-admin', 'HR-SYR', 'HR-ALP'] as $name) {
        Role::findOrCreate($name, 'web');
    }

    $this->staff = function (?Position $position = null, bool $contract = true): User {
        $employee = Employee::factory()->create(['is_active' => true]);

        if ($contract) {
            Contract::factory()->for($employee)->create([
                'position_id' => ($position ?? Position::factory()->create())->id,
                'type' => ContractTypeEnum::FullTime->value,
                'is_active' => true,
            ]);
        }

        return User::factory()->create(['employee_id' => $employee->id]);
    };

    $this->names = fn (User $user): array => $user->fresh()->roles()->pluck('roles.name')->sort()->values()->all();
});

test('the lead of a staffed position gets employee and manager', function () {
    $lead = Position::factory()->create();
    $leadUser = ($this->staff)($lead);
    ($this->staff)(Position::factory()->create(['direct_manager_id' => $lead->id]));

    $changes = app(OrgRoleSync::class)->syncUser($leadUser);

    expect($changes['added'])->toBe(['employee', 'manager'])
        ->and(($this->names)($leadUser))->toBe(['employee', 'manager']);
});

test('the lead of a vacant position only gets employee, and loses a manager role held before', function () {
    $lead = Position::factory()->create();
    Position::factory()->create(['direct_manager_id' => $lead->id]);
    $leadUser = ($this->staff)($lead);
    $leadUser->assignRole('manager');

    $changes = app(OrgRoleSync::class)->syncUser($leadUser);

    expect($changes['removed'])->toBe(['manager'])
        ->and(($this->names)($leadUser))->toBe(['employee']);
});

test('a general manager, by the HR or the Tracking name, is not given manager', function (string $generalManagerRole) {
    $lead = Position::factory()->create();
    $leadUser = ($this->staff)($lead);
    ($this->staff)(Position::factory()->create(['direct_manager_id' => $lead->id]));
    $leadUser->assignRole(Role::findOrCreate($generalManagerRole, 'web'));

    app(OrgRoleSync::class)->syncUser($leadUser);

    expect(($this->names)($leadUser))->not->toContain('manager');
})->with(['general-manager', 'General Manager']);

test('an HR role is suspended without a running contract, HR Syria is told, and it comes back with a contract', function () {
    $hrSyria = ($this->staff)();
    $hrSyria->assignRole('HR-SYR');
    $user = ($this->staff)(contract: false);
    $user->assignRole('HR-ALP');

    $changes = app(OrgRoleSync::class)->syncUser($user);

    expect($changes['suspended'])->toBe(['HR-ALP'])
        ->and(($this->names)($user))->toBe(['employee'])
        ->and(UserRoleSuspension::query()->where('user_id', $user->id)->count())->toBe(1);
    Notification::assertSentTo($hrSyria, JourneyNotice::class);

    Contract::factory()->create(['employee_id' => $user->employee_id, 'type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);
    $changes = app(OrgRoleSync::class)->syncUser($user->fresh());

    expect($changes['restored'])->toBe(['HR-ALP'])
        ->and(($this->names)($user))->toBe(['HR-ALP', 'employee'])
        ->and(UserRoleSuspension::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('Tracking roles survive the sync, even without a running contract', function () {
    $tracking = ['Super Admin', 'General Manager', 'Managers', 'MEAL', 'Team Member'];
    $user = ($this->staff)(contract: false);

    foreach ($tracking as $name) {
        $user->assignRole(Role::findOrCreate($name, 'web'));
    }
    $user->assignRole('super-admin');

    app(OrgRoleSync::class)->syncUser($user);
    app(OrgRoleSync::class)->syncUser($user->fresh());

    $held = ($this->names)($user);

    expect($held)->toContain(...$tracking)
        ->and($held)->not->toContain('super-admin')
        ->and(UserRoleSuspension::query()->where('user_id', $user->id)->count())->toBe(1);
});

test('the active role moves only when it pointed at a suspended role', function () {
    $user = ($this->staff)(contract: false);
    $meal = Role::findOrCreate('MEAL', 'web');
    $user->assignRole($meal, 'HR-ALP');

    $user->forceFill(['active_role_id' => $meal->id])->save();
    app(OrgRoleSync::class)->syncUser($user->fresh());
    expect($user->fresh()->active_role_id)->toBe($meal->id);

    $other = ($this->staff)(contract: false);
    $other->assignRole('HR-ALP');
    $other->forceFill(['active_role_id' => Role::findByName('HR-ALP', 'web')->id])->save();
    app(OrgRoleSync::class)->syncUser($other->fresh());
    expect($other->fresh()->active_role_id)->toBe(Role::findByName('employee', 'web')->id);
});

test('a user whose employee is inactive is left alone', function () {
    $user = ($this->staff)(contract: false);
    $user->employee->forceFill(['is_active' => false])->save();
    $user->assignRole('HR-ALP');

    $changes = app(OrgRoleSync::class)->syncUser($user->fresh());

    expect(array_merge(...array_values($changes)))->toBe([])
        ->and(($this->names)($user))->toBe(['HR-ALP']);
});

test('the command syncs every active employee and runs every evening', function () {
    $user = ($this->staff)();

    $this->artisan('access:sync-org-roles')->assertSuccessful();

    expect(($this->names)($user))->toBe(['employee']);

    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'access:sync-org-roles'));

    expect($event?->expression)->toBe('55 21 * * *');
});
