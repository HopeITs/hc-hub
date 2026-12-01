<?php

use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| The work days & hours section on an employee's profile: HR of the city and
| the direct or technical manager see it with the button that changes the days,
| the employee reads their own without it, a colleague sees nothing.
*/

beforeEach(function () {
    HrAccess::flush();
    $this->travelTo('2026-11-10 10:00:00');

    $this->city = City::factory()->create();
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->user = function (string $role, array $permissions = [], ?Employee $employee = null): User {
        $user = User::factory()->role($role)->create(['employee_id' => $employee?->id]);
        $user->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));

        return $user->fresh();
    };

    $this->contractFor = fn (Employee $employee, array $overrides = []): Contract => Contract::factory()->for($employee)->create(array_merge([
        'contract_type_id' => 1, 'start_date' => '2026-10-01', 'end_date' => '2027-05-31', 'is_active' => true,
    ], $overrides));

    // Sunday to Thursday, 09:00–17:00, at a center closed on Friday and Saturday.
    $this->subject = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    $center = Center::factory()->create(['city_id' => $this->city->id, 'weekends' => '5,6']);
    ($this->contractFor)($this->subject, [
        'position_id' => Position::factory()->create(['city_id' => $this->city->id, 'center_id' => $center->id, 'max_emp' => 5])->id,
        'weekly_hours' => 40, 'schedule_mode' => ScheduleMode::Fixed->value,
        'work_day_from' => 0, 'work_day_to' => 4, 'work_hours_from' => '09:00', 'work_hours_to' => '17:00',
    ]);

    $this->manager = function (): array {
        $employee = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
        $contract = ($this->contractFor)($employee);

        return [($this->user)('manager', ['employees.view'], $employee), $contract->position];
    };

    $this->profile = fn (User $user) => Livewire::actingAs($user)->test('hr::employees.show', ['employee' => $this->subject->fresh()]);
});

test('HR of the city sees the section and the button', function () {
    ($this->profile)(($this->user)('HR-'.strtoupper($this->city->slug), ['employees.view', 'contracts.view', 'contracts.update']))
        ->assertSee(__('hr_contracts.work_days.title'))
        ->assertSeeHtml('data-test="edit-work-days"');
});

test('the direct and the technical manager get the button', function () {
    [$direct, $directPosition] = ($this->manager)();
    [$technical, $technicalPosition] = ($this->manager)();
    $this->subject->latestActiveContract()->position->update([
        'direct_manager_id' => $directPosition->id,
        'tech_manager_id' => $technicalPosition->id,
    ]);

    foreach ([$direct, $technical] as $manager) {
        ($this->profile)($manager)
            ->assertSee(__('hr_contracts.work_days.title'))
            ->assertSeeHtml('data-test="edit-work-days"');
    }
});

test('the employee reads their own without the button and a colleague sees nothing', function () {
    ($this->profile)(($this->user)('employee', [], $this->subject))
        ->assertSee(__('hr_contracts.work_days.title'))
        ->assertSee('09:00')
        ->assertDontSeeHtml('data-test="edit-work-days"');

    $colleague = Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]);
    ($this->profile)(($this->user)('employee', ['employees.view'], $colleague))
        ->assertDontSee(__('hr_contracts.work_days.title'));
});
