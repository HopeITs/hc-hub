<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;

/*
| UAT gaps (roadmap 6.2): the Tracking roles hold no HR permission, so the HR
| lists stay closed to them, a Team Member sees only their own timesheet month,
| and Ask never hands them someone else's contract.
*/

beforeEach(function () {
    HrAccess::flush();
});

test('a Tracking role without an HR role cannot open the employees or contracts list', function (string $role) {
    $user = userWithRole($role);

    $this->actingAs($user)->get(route('hr.employees.index'))->assertForbidden();
    $this->actingAs($user)->get(route('hr.contracts.index'))->assertForbidden();
})->with([
    'Public Relations',
    'Public Relations Manager',
    'General Manager',
    'Financial',
    'MEAL',
    'Managers',
    'Media Team',
    'Team Member',
]);

test('a Team Member cannot open another employees attendance month or day', function () {
    $city = City::factory()->create();
    $position = fn (): Position => Position::factory()->create(['city_id' => $city->id]);
    $makeEmployee = function () use ($city, $position): Employee {
        $employee = Employee::factory()->create(['city_id' => $city->id]);
        Contract::factory()->create([
            'employee_id' => $employee->id,
            'position_id' => $position()->id,
            'weekly_hours' => 40,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        return $employee;
    };

    $mine = $makeEmployee();
    $other = $makeEmployee();
    $viewer = userWithRole('Team Member', $mine->id);

    $fresh = fn () => Livewire::actingAs($viewer)->test('hr::attendance.timesheets')->set('month', '2026-09');

    $fresh()->call('openMonth', $other->id)->assertForbidden();
    $fresh()->call('openDay', $other->id, '2026-09-10')->assertForbidden();

    $fresh()->call('openMonth', $mine->id)->assertOk()->assertSet('monthEmployeeId', $mine->id);
});

test('Ask never returns another employees contract to a Team Member, but does to HR', function () {
    $employee = Employee::query()->findOrFail(insertHrEmployee(null, 'Rana', 'Contractor'));
    $employee->update(['first_name_ar' => 'رنا']);
    Contract::factory()->for($employee)->create(['is_active' => true]);

    $ask = fn ($user, string $query): array => collect(
        Livewire::actingAs($user)->test('desk.ask')->set('query', $query)->instance()->results['groups'],
    )->firstWhere('source', 'contracts')['items'] ?? [];

    $teamMember = userWithRole('Team Member');
    $hr = userWithRole('Team Member');
    $hr->givePermissionTo('contracts.view');

    expect($ask($teamMember, 'rana'))->toBe([])
        ->and($ask($teamMember, 'contractor'))->toBe([])
        ->and($ask($hr->fresh(), 'rana'))->not->toBe([]);
});
