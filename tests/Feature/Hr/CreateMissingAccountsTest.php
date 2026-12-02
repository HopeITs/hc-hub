<?php

use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\RecruitmentHiringConversion;

/*
| employees:create-missing-accounts (hc-hr 4d3e8a26, 30ddeb84, e4693261): a by-hand repair that
| lists employees without a login and, with --apply, makes each the way a contract would.
*/

beforeEach(function () {
    Role::findOrCreate('employee', 'web');

    $this->employee = function (string $username, bool $contract = true, bool $active = true): Employee {
        $employee = Employee::factory()->create(['is_active' => $active, 'username' => $username]);

        if ($contract) {
            Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);
        }

        return $employee;
    };
});

test('it lists by default and writes nothing', function () {
    $employee = ($this->employee)('rana');

    $this->artisan('employees:create-missing-accounts')
        ->expectsOutputToContain('would get rana@hcsyria.org')
        ->expectsOutputToContain('Nothing was written')
        ->assertSuccessful();

    expect(User::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

test('--apply creates the login with the employee role active, and --dry-run wins over it', function () {
    $employee = ($this->employee)('sami');

    $this->artisan('employees:create-missing-accounts --apply --dry-run')->assertSuccessful();
    expect(User::query()->where('employee_id', $employee->id)->exists())->toBeFalse();

    $this->artisan('employees:create-missing-accounts --apply')
        ->expectsOutputToContain('1 account(s) created.')
        ->assertSuccessful();

    $user = User::query()->where('employee_id', $employee->id)->sole();
    expect($user->email)->toBe('sami@hcsyria.org')
        ->and($user->hasRole('employee'))->toBeTrue()
        ->and($user->activeRole?->name)->toBe('employee');
});

test('no username or no running contract is only listed', function () {
    ($this->employee)('');
    ($this->employee)('lina', contract: false);

    $this->artisan('employees:create-missing-accounts --apply')
        ->expectsOutputToContain('skipped, no username')
        ->expectsOutputToContain('skipped, no running contract')
        ->expectsOutputToContain('0 account(s) created.')
        ->assertSuccessful();
});

test('an employee hired through a converted recruitment offer is left out', function () {
    $employee = ($this->employee)('omar');

    Schema::withoutForeignKeyConstraints(fn () => DB::table('recruitment_hiring_conversions')->insert([
        'job_offer_id' => 1, 'job_offer_version_id' => 1, 'applicant_id' => 1, 'employee_id' => $employee->id,
        'employee_payload_json' => '{}', 'status' => RecruitmentHiringConversion::STATUS_CONVERTED,
        'started_at' => now(), 'converted_by_user_id' => 1,
    ]));

    $this->artisan('employees:create-missing-accounts')
        ->doesntExpectOutputToContain('omar')
        ->assertSuccessful();
});

test('inactive employees with a running contract are included only on request', function () {
    ($this->employee)('nour', active: false);

    $this->artisan('employees:create-missing-accounts')->doesntExpectOutputToContain('nour')->assertSuccessful();
    $this->artisan('employees:create-missing-accounts --include-inactive')->expectsOutputToContain('would get nour@hcsyria.org')->assertSuccessful();
});
