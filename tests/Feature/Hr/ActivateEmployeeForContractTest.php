<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Contracts\ActivateEmployeeForContract;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| Characterization tests for account activation (roadmap 2.1, D13): a real,
| active contract activates its employee and gives them a login named after
| their username. A taken work email, a draft contract or a draft employee
| create nothing.
*/

test('an active contract activates its employee and creates their login', function () {
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'Rana.Haddad']);
    $contract = Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);

    expect(app(ActivateEmployeeForContract::class)->handle($contract))->toBe(ActivateEmployeeForContract::ACCOUNT_CREATED);

    $employee->refresh();
    $user = User::query()->where('employee_id', $employee->id)->sole();

    expect($employee->is_active)->toBeTrue()
        ->and($employee->digital_id_token)->not->toBeNull()
        ->and($user->email)->toBe('rana.haddad@hcsyria.org');
});

test('running it again for the same employee creates no second login', function () {
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'sami']);
    $contract = Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);

    app(ActivateEmployeeForContract::class)->handle($contract);

    expect(app(ActivateEmployeeForContract::class)->handle($contract))->toBe(ActivateEmployeeForContract::NONE)
        ->and(User::query()->where('employee_id', $employee->id)->count())->toBe(1);
});

test('a work email already in use creates no login but still activates the employee', function () {
    User::factory()->create(['email' => 'sami@hcsyria.org']);
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'sami']);
    $contract = Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);

    expect(app(ActivateEmployeeForContract::class)->handle($contract))->toBe(ActivateEmployeeForContract::EMAIL_TAKEN)
        ->and(User::query()->where('employee_id', $employee->id)->exists())->toBeFalse()
        ->and($employee->fresh()->is_active)->toBeTrue();
});

test('a draft contract or an inactive contract changes nothing', function (array $contractState) {
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'lina']);
    $contract = Contract::factory()->for($employee)->create($contractState);

    expect(app(ActivateEmployeeForContract::class)->handle($contract))->toBe(ActivateEmployeeForContract::NONE)
        ->and($employee->fresh()->is_active)->toBeFalse()
        ->and(User::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
})->with([
    'draft contract' => [['type' => ContractTypeEnum::Draft->value, 'is_active' => true]],
    'inactive contract' => [['type' => ContractTypeEnum::FullTime->value, 'is_active' => false]],
]);

test('an employee whose record is still a draft is not activated', function () {
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'omar']);
    $employee->forceFill(['record_status' => Employee::RECORD_DRAFT])->save();
    $contract = Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);

    expect(app(ActivateEmployeeForContract::class)->handle($contract))->toBe(ActivateEmployeeForContract::NONE)
        ->and($employee->fresh()->is_active)->toBeFalse();
});

test('ensureAccount makes the login without activating the employee, once, and never for a draft', function () {
    $employee = Employee::factory()->create(['is_active' => false, 'username' => 'huda']);
    $activation = app(ActivateEmployeeForContract::class);

    expect($activation->ensureAccount($employee))->toBe(ActivateEmployeeForContract::ACCOUNT_CREATED)
        ->and($activation->ensureAccount($employee))->toBe(ActivateEmployeeForContract::NONE)
        ->and(User::query()->where('employee_id', $employee->id)->count())->toBe(1)
        ->and($employee->fresh()->is_active)->toBeFalse();

    $draft = Employee::factory()->create(['username' => 'draft.person']);
    $draft->forceFill(['record_status' => Employee::RECORD_DRAFT])->save();

    expect($activation->ensureAccount($draft))->toBe(ActivateEmployeeForContract::NONE);
});

test('HR creates a missing login from the onboarding journey, and a stranger may not', function () {
    HrAccess::flush();
    $city = City::factory()->create();
    $employee = Employee::factory()->create(['username' => 'maya', 'city_id' => $city->id]);
    Contract::factory()->for($employee)->create(['type' => ContractTypeEnum::FullTime->value, 'is_active' => true]);

    Livewire::actingAs(User::factory()->create())
        ->test('hr::employees.journeys', ['employeeId' => $employee->id])
        ->assertForbidden();

    $hr = User::factory()->role('HR-'.strtoupper($city->slug))->create();
    $hr->givePermissionTo(Permission::findOrCreate('employees.update', 'web'));

    Livewire::actingAs($hr->fresh())
        ->test('hr::employees.journeys', ['employeeId' => $employee->id])
        ->assertSeeHtml('data-test="create-login-account"')
        ->call('createLoginAccount')
        ->assertDontSeeHtml('data-test="create-login-account"');

    expect(User::query()->where('employee_id', $employee->id)->value('email'))->toBe('maya@hcsyria.org');
});
