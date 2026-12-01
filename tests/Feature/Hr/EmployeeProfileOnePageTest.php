<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractType as EmploymentType;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| One employee page (roadmap 3.5): the profile is where a person's name leads
| from the other modules, it carries the equipment HR handed them, and on
| their own profile it points to their sign-in settings.
*/

beforeEach(function () {
    HrAccess::flush();
    Employee::forgetPickerOptions();
});

test('a linked employee chip opens the active employee\'s profile', function () {
    $employee = Employee::factory()->create(['username' => 'lina.saleh', 'is_active' => true]);

    $this->blade('<x-ui.employee-chip :employee="$employee" compact link />', ['employee' => $employee->fresh()])
        ->assertSee('href="'.route('hr.employees.show', ['employee' => 'lina.saleh']).'"', false)
        ->assertSee('data-employee-link="'.$employee->id.'"', false);
});

test('a chip stays plain text for a former employee, and wherever the link was not asked for', function () {
    $former = Employee::factory()->create(['username' => 'old.hand', 'is_active' => false]);
    $active = Employee::factory()->create(['username' => 'still.here', 'is_active' => true]);

    $this->blade('<x-ui.employee-chip :employee="$employee" compact link />', ['employee' => $former->fresh()])
        ->assertDontSee('data-employee-link', false);

    $this->blade('<x-ui.employee-chip :employee="$employee" compact />', ['employee' => $active->fresh()])
        ->assertDontSee('data-employee-link', false);
});

test('a person\'s own profile points to their sign-in settings, a colleague\'s does not', function () {
    $employee = Employee::factory()->create(['username' => 'own.page', 'is_active' => true]);
    $self = User::factory()->create(['employee_id' => $employee->id])->fresh();
    $colleague = User::factory()->create(['employee_id' => Employee::factory()->create()->id])->fresh();

    $this->actingAs($self)->get(route('hr.employees.me'))
        ->assertOk()
        ->assertSee('data-test="own-security"', false)
        ->assertSee('href="'.route('security.edit').'"', false);

    $this->actingAs($colleague)->get(route('hr.employees.show', ['employee' => 'own.page']))
        ->assertOk()
        ->assertDontSee('data-test="own-security"', false);
});

test('the Equipment tab is offered to whoever may edit the employee, and to nobody else', function () {
    $employee = Employee::factory()->create(['username' => 'has.items', 'is_active' => true]);
    $self = User::factory()->create(['employee_id' => $employee->id])->fresh();
    $editor = User::factory()->create(['employee_id' => Employee::factory()->create()->id]);
    $editor->assignRole(Role::findOrCreate('HR-SYR', 'web'));
    $editor->givePermissionTo(Permission::findOrCreate('employees.update', 'web'));
    $editor = $editor->fresh();
    HrAccess::flush();

    $asEditor = Livewire::actingAs($editor)->withQueryParams(['tab' => 'equipment'])->test('hr::employees.show', ['employee' => $employee]);
    $asSelf = Livewire::actingAs($self)->withQueryParams(['tab' => 'equipment'])->test('hr::employees.show');

    expect($asEditor->instance()->visibleTabs())->toContain('equipment')
        ->and($asSelf->instance()->visibleTabs())->not->toContain('equipment');

    $asEditor->assertSet('tab', 'equipment')->assertSee(__('hr_checklists.employee.checklist_title'));
    $asSelf->assertSet('tab', 'overview');
});

test('HR sees a hire\'s next signed contract and its position before the first day, a colleague does not', function () {
    app()->setLocale('en');
    $this->travelTo('2026-10-21 10:00:00');
    $city = City::factory()->create();
    $hire = Employee::factory()->create(['username' => 'upcoming.hire', 'is_active' => true, 'city_id' => $city->id]);
    $position = Position::factory()->create(['city_id' => $city->id, 'title_en' => 'Field Coordinator']);
    Contract::factory()->create(['employee_id' => $hire->id, 'type' => EmploymentType::Draft->value, 'start_date' => '2026-10-28', 'end_date' => '2027-10-27', 'is_active' => true]);
    Contract::factory()->create(['employee_id' => $hire->id, 'position_id' => $position->id, 'type' => EmploymentType::FullTime->value, 'start_date' => '2026-11-02', 'end_date' => '2027-11-01', 'is_active' => true]);

    $hr = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);
    $hr->assignRole(Role::findOrCreate('HR-'.strtoupper($city->slug), 'web'));
    HrAccess::flush();

    Livewire::actingAs($hr->fresh())->test('hr::employees.show', ['employee' => $hire])
        ->assertSeeHtml('data-test="upcoming-contract"')
        ->assertSee(__('hr_employees.profile.contract_starts_on', ['date' => now()->setDate(2026, 11, 2)->translatedFormat(__('formats.date'))]))
        ->assertSee('Field Coordinator');

    $colleague = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id])->fresh();

    Livewire::actingAs($colleague)->test('hr::employees.show', ['employee' => $hire])
        ->assertDontSeeHtml('data-test="upcoming-contract"');
});
