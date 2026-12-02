<?php

use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\RecruitmentInterviewSchedulingService;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Recruitment\StaffPicker;

test('interview times are entered in Damascus time whatever the server timezone, and strict dates are kept', function () {
    config(['app.timezone' => 'UTC']);
    $scheduling = app(RecruitmentInterviewSchedulingService::class);

    $startsAt = $scheduling->parseLocal('2026-10-10 18:45');

    expect($scheduling->timezone())->toBe('Asia/Damascus')
        ->and($startsAt->getTimezone()->getName())->toBe('UTC')
        ->and($startsAt->format('Y-m-d H:i'))->toBe('2026-10-10 15:45')
        ->and($scheduling->parseLocal('2026-02-30 10:00'))->toBeNull();
});

test('the staff pickers name each active colleague with their position and email, and leave out inactive ones', function () {
    $this->travelTo('2026-10-21 10:00:00');
    $position = Position::factory()->create(['title_en' => 'Field Coordinator']);
    $employee = Employee::factory()->create(['first_name_en' => 'Rana', 'last_name_en' => 'Haddad', 'is_active' => true]);
    Contract::factory()->create(['employee_id' => $employee->id, 'position_id' => $position->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
    $staff = User::factory()->create(['email' => 'rana@example.com', 'employee_id' => $employee->id]);
    $gone = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => false])->id]);

    $options = StaffPicker::options(User::query());

    expect($options[$staff->id])->toBe('Rana Haddad · Field Coordinator · rana@example.com')
        ->and($options)->not->toHaveKey($gone->id);
});
