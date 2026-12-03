<?php

use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Journeys\NewColleagueWelcome;
use Modules\Hr\Support\Recruitment\Notifications\NewEmployeeWelcome;

beforeEach(function () {
    $this->travelTo('2026-12-01 09:00:00');
    Notification::fake();

    $this->city = City::factory()->create();
    $this->position = Position::factory()->create();
    $this->staffOn = function (Position $position, ?City $city = null): User {
        $employee = Employee::factory()->create(['city_id' => ($city ?? $this->city)->id, 'is_active' => true, 'welcomed_at' => null]);
        Contract::factory()->create(['employee_id' => $employee->id, 'position_id' => $position->id, 'type' => 1, 'is_active' => true, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

        return User::factory()->create(['employee_id' => $employee->id]);
    };
});

test('a new employee is welcomed on the first day, to colleagues of the same department and city only, and once', function () {
    $colleague = ($this->staffOn)($this->position);
    $otherDepartment = ($this->staffOn)(Position::factory()->create());
    $otherCity = ($this->staffOn)(Position::factory()->create(['department_id' => $this->position->department_id]), City::factory()->create());
    Employee::query()->update(['welcomed_at' => now()]);

    $newcomer = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    $contract = Contract::factory()->create(['employee_id' => $newcomer->id, 'position_id' => Position::factory()->create(['department_id' => $this->position->department_id])->id, 'type' => 1, 'is_active' => true, 'start_date' => '2026-12-08', 'end_date' => '2027-06-30']);
    $welcomes = app(NewColleagueWelcome::class);

    // Saved before it starts: nobody is told yet.
    $welcomes->forContract($contract);
    expect($welcomes->sendDue())->toBe(0);
    Notification::assertNotSentTo($colleague, NewEmployeeWelcome::class);

    $this->travelTo('2026-12-08 08:14:00');
    expect($welcomes->sendDue())->toBe(1)
        ->and($newcomer->fresh()->welcomed_at)->not->toBeNull()
        ->and($welcomes->sendDue())->toBe(0);

    Notification::assertSentTo($colleague, NewEmployeeWelcome::class);
    Notification::assertNotSentTo([$otherDepartment, $otherCity], NewEmployeeWelcome::class);
    Notification::assertSentTimes(NewEmployeeWelcome::class, 1);
});

test('a contract that already started welcomes at once, and a second contract never does', function () {
    $colleague = ($this->staffOn)($this->position);
    Employee::query()->update(['welcomed_at' => now()]);
    $welcomes = app(NewColleagueWelcome::class);

    $newcomer = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    $first = Contract::factory()->create(['employee_id' => $newcomer->id, 'position_id' => $this->position->id, 'type' => 1, 'is_active' => true, 'start_date' => '2026-11-20', 'end_date' => '2027-06-30']);
    $welcomes->forContract($first);
    Notification::assertSentTo($colleague, NewEmployeeWelcome::class);

    $returning = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    Contract::factory()->create(['employee_id' => $returning->id, 'position_id' => $this->position->id, 'type' => 1, 'is_active' => false, 'start_date' => '2025-01-01', 'end_date' => '2025-12-31']);
    $again = Contract::factory()->create(['employee_id' => $returning->id, 'position_id' => $this->position->id, 'type' => 1, 'is_active' => true, 'start_date' => '2026-11-20', 'end_date' => '2027-06-30']);
    $welcomes->forContract($again);

    expect($returning->fresh()->welcomed_at)->toBeNull();
    Notification::assertSentTimes(NewEmployeeWelcome::class, 1);
});
