<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Contracts\SaveContract;
use Modules\Hr\Enums\ContractPlace;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Enums\Currency;
use Modules\Hr\Enums\PayMode;
use Modules\Hr\Enums\SalaryPer;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess as SettingsHrAccess;
use Spatie\Permission\Models\Permission;

/*
| A regional HR role (HR-<CITY>) works inside its own city only: the
| employee, contract and position registers list nothing from another city,
| and every page, Livewire action, route and picker refuses a record from
| one, however its id reaches the server.
*/

const CITY_ISOLATION_PERMISSIONS = [
    'employees.view', 'employees.create', 'employees.update', 'employees.delete', 'employees.export',
    'contracts.view', 'contracts.create', 'contracts.update', 'contracts.delete', 'contracts.export',
    'positions.view', 'positions.create', 'positions.update', 'positions.delete',
];

beforeEach(function () {
    $this->travelTo('2026-11-17 10:00:00');
    SettingsHrAccess::flush();

    $this->type = ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->place = function (string $name): array {
        $city = City::factory()->create();
        $employee = Employee::factory()->create(['city_id' => $city->id, 'first_name_en' => $name, 'username' => strtolower($name).'.person', 'is_active' => true]);
        $position = Position::factory()->create(['city_id' => $city->id, 'center_id' => null, 'title_en' => $name.' Officer', 'max_emp' => 5, 'exist_emp' => 1, 'is_active' => true]);
        $contract = Contract::factory()->for($employee)->for($position)->create([
            'contract_type_id' => $this->type->id, 'start_date' => '2026-11-01', 'end_date' => '2027-10-31',
            'weekly_hours' => 40, 'schedule_mode' => ScheduleMode::Fixed->value,
            'type' => ContractTypeEnum::FullTime->value, 'place' => ContractPlace::Onsite->value,
            'work_hours_from' => '08:00', 'work_hours_to' => '16:00', 'is_active' => true,
            'pay_mode' => PayMode::Fixed->value, 'currency' => Currency::USD->value, 'salary' => 500, 'salary_per' => SalaryPer::Month->value,
        ]);

        return compact('city', 'employee', 'position', 'contract');
    };

    $this->own = ($this->place)('Ownname');
    $this->other = ($this->place)('Othername');

    $this->hr = User::factory()->role('HR-'.strtoupper($this->own['city']->slug))->create();
    $this->hr->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), CITY_ISOLATION_PERMISSIONS));
    $this->hr = $this->hr->fresh();

    $this->form = fn (Employee $employee, Position $position): array => [
        'employee_id' => $employee->id, 'position_id' => $position->id, 'contract_type_id' => $this->type->id,
        'type' => ContractTypeEnum::FullTime->value, 'place' => ContractPlace::Onsite->value, 'is_active' => true,
        'start_date' => '2026-11-01', 'end_date' => '2027-10-31', 'weekly_hours' => 40,
        'schedule_mode' => ScheduleMode::Fixed->value, 'work_hours_from' => '08:00', 'work_hours_to' => '16:00',
        'pay_mode' => PayMode::Fixed->value, 'currency' => Currency::USD->value, 'salary' => '700', 'salary_per' => SalaryPer::Month->value,
    ];
});

test('the employee, contract and position registers list only the own city', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.index')
        ->assertSee('Ownname')
        ->assertDontSee('Othername');

    Livewire::actingAs($this->hr)->test('hr::contracts.index')
        ->assertSee('Ownname')
        ->assertDontSee('Othername');

    Livewire::actingAs($this->hr)->test('hr::positions.index')
        ->assertSee('Ownname Officer')
        ->assertDontSee('Othername Officer');
});

test('a city filter naming another city does not widen the employee register', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.index')
        ->set('city', (string) $this->other['city']->id)
        ->assertDontSee('Othername');
});

test('the employee export holds only the own city', function () {
    $page = Livewire::actingAs($this->hr)->test('hr::employees.index')
        ->call('exportCsv')
        ->assertFileDownloaded();

    $ids = collect(downloadedCsv($page))->skip(1)->pluck(0)->map(fn (mixed $id): int => (int) $id)->all();

    expect($ids)->toContain($this->own['employee']->id)
        ->not->toContain($this->other['employee']->id);
});

test('pages of the own city open', function () {
    $this->actingAs($this->hr);

    $this->get(route('hr.employees.edit', $this->own['employee']))->assertOk();
    $this->get(route('hr.contracts.show', $this->own['contract']))->assertOk();
    $this->get(route('hr.contracts.edit', $this->own['contract']))->assertOk();
    $this->get(route('hr.contracts.print', $this->own['contract']))->assertOk();
});

test('pages of another city are refused', function (string $route, string $record) {
    $this->actingAs($this->hr)
        ->get(route($route, $this->other[$record]))
        ->assertForbidden();
})->with([
    'employee edit' => ['hr.employees.edit', 'employee'],
    'contract page' => ['hr.contracts.show', 'contract'],
    'contract edit' => ['hr.contracts.edit', 'contract'],
    'contract renew' => ['hr.contracts.renew', 'contract'],
    'contract print' => ['hr.contracts.print', 'contract'],
    'contract legal print' => ['hr.contracts.legal', 'contract'],
]);

test('another citys employee profile shows no records, private details or edit rights', function () {
    Livewire::actingAs($this->hr)->test('hr::employees.show', ['employee' => $this->other['employee']])
        ->assertSet('canViewRecords', false)
        ->assertSet('canViewPrivate', false)
        ->assertSet('canEdit', false)
        ->assertSet('canViewFinancial', false)
        ->set('tab', 'contracts')
        ->assertSet('tab', 'overview');
});

test('saving a contract for another citys employee is refused and nothing is written', function () {
    $before = Contract::query()->count();

    expect(fn () => app(SaveContract::class)->handle(null, ($this->form)($this->other['employee'], $this->other['position']), [], $this->hr))
        ->toThrow(ValidationException::class);

    expect(Contract::query()->count())->toBe($before);
});

test('editing another citys contract is refused and leaves it unchanged', function () {
    $contract = $this->other['contract'];

    expect(fn () => app(SaveContract::class)->handle($contract, ($this->form)($this->other['employee'], $this->other['position']), [], $this->hr))
        ->toThrow(AuthorizationException::class);

    expect($contract->fresh()->salary)->toBe('500.00');
});

test('editing an own contract still saves', function () {
    $contract = $this->own['contract'];

    app(SaveContract::class)->handle($contract, ($this->form)($this->own['employee'], $this->own['position']), [], $this->hr);

    expect($contract->fresh()->salary)->toBe('700.00');
});

test('a contract for an own employee cannot be placed on another citys position', function () {
    $newcomer = Employee::factory()->create(['city_id' => $this->own['city']->id, 'is_active' => false]);

    expect(fn () => app(SaveContract::class)->handle(null, ($this->form)($newcomer, $this->other['position']), [], $this->hr))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('form.position_id'));

    expect(Contract::query()->where('employee_id', $newcomer->id)->exists())->toBeFalse();
});

test('renewing an own contract onto another citys position is refused', function () {
    $source = $this->own['contract'];
    $form = [...($this->form)($this->own['employee'], $this->other['position']), 'start_date' => '2027-11-01', 'end_date' => '2028-10-31'];

    expect(fn () => app(SaveContract::class)->handle(null, $form, [], $this->hr, $source))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('form.position_id'));

    expect(Contract::query()->where('position_id', $this->other['position']->id)->where('employee_id', $this->own['employee']->id)->exists())->toBeFalse();
});

test('the position register refuses to toggle or delete another citys position', function (string $action) {
    Livewire::actingAs($this->hr)->test('hr::positions.index')
        ->call('confirm', $action, $this->other['position']->id)
        ->assertForbidden();

    expect($this->other['position']->fresh()->is_active)->toBeTrue();
})->with(['toggle', 'delete']);

test('the position managers picker refuses another citys position and answers for the own', function () {
    $this->actingAs($this->hr)
        ->getJson(route('employees.picker-options', ['scope' => 'hr.position-managers', 'position' => $this->other['position']->id]))
        ->assertForbidden();

    $this->actingAs($this->hr)
        ->getJson(route('employees.picker-options', ['scope' => 'hr.position-managers', 'position' => $this->own['position']->id]))
        ->assertOk();
});
