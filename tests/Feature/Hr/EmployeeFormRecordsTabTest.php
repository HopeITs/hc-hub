<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
| The employee form's Education, Experience and Courses tabs (one component,
| a `kind` prop): HR-style repeater rows saved through the profile's own
| action. HR in scope edits every row; the active owner may only add rows.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->city = City::factory()->create();
    $this->employee = Employee::factory()->create(['city_id' => $this->city->id, 'username' => 'lina.saleh', 'is_active' => true]);
    $this->self = User::factory()->create(['employee_id' => $this->employee->id])->fresh();

    Role::findOrCreate('HR-'.strtoupper($this->city->slug), 'web')->givePermissionTo(
        Permission::findOrCreate('employees.view', 'web'),
        Permission::findOrCreate('employees.update', 'web'),
    );

    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create()->fresh();
    $this->colleague = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $this->city->id])->id])->fresh();
});

function recordsTab(User $user, Employee $employee, string $kind)
{
    return Livewire::actingAs($user)->test('hr::employees.form-records', ['employeeId' => $employee->id, 'kind' => $kind]);
}

test('each kind renders its fields for HR', function () {
    recordsTab($this->hr, $this->employee, 'education')->call('addRow')
        ->assertSeeHtml('wire:model="rows.0.degree"')->assertSeeHtml('data-test="save-records"');
    recordsTab($this->hr, $this->employee, 'experience')->call('addRow')->assertSeeHtml('wire:model="rows.0.job_title"');
    recordsTab($this->hr, $this->employee, 'course')->call('addRow')->assertSeeHtml('wire:model="rows.0.organization"');
});

test('added rows are saved and the saved row is kept on reload', function () {
    recordsTab($this->hr, $this->employee, 'education')->call('addRow')
        ->set('rows.0.name', 'Engineering')->set('rows.0.degree', '2')
        ->call('save')->assertHasNoErrors()->assertSet('rows.0.name', 'Engineering');

    recordsTab($this->hr, $this->employee, 'experience')->call('addRow')
        ->set('rows.0.job_title', 'Teacher')->set('rows.0.company', 'School')->set('rows.0.start_date', '2020-01-01')
        ->call('save')->assertHasNoErrors();

    recordsTab($this->hr, $this->employee, 'course')->call('addRow')
        ->set('rows.0.title', 'First aid')->set('rows.0.organization', 'Personal')
        ->call('save')->assertHasNoErrors();

    $employee = $this->employee->fresh();
    expect($employee->educations()->pluck('name')->all())->toBe(['Engineering'])
        ->and($employee->experiences()->pluck('company')->all())->toBe(['School'])
        ->and($employee->courses()->pluck('title')->all())->toBe(['First aid']);
});

test('HR changes a saved row and removes one', function () {
    $keep = $this->employee->educations()->create(['name' => 'Law', 'specialization' => '', 'degree' => 2, 'status' => 1]);
    $drop = $this->employee->educations()->create(['name' => 'Art', 'specialization' => '', 'degree' => 1, 'status' => 1]);

    $component = recordsTab($this->hr, $this->employee, 'education')->assertCount('rows', 2);
    $index = collect($component->get('rows'))->search(fn (array $row): bool => $row['id'] === $drop->id);

    $component->call('removeRow', $index);
    expect($this->employee->educations()->whereKey($drop->id)->exists())->toBeFalse();

    $component->set('rows.0.name', 'Public law')->call('save')->assertHasNoErrors();
    expect($keep->fresh()->name)->toBe('Public law');
});

test('a row missing its required fields shows the error', function () {
    recordsTab($this->hr, $this->employee, 'experience')->call('addRow')->call('save')
        ->assertHasErrors(['rows.0.job_title', 'rows.0.company', 'rows.0.start_date'])
        ->assertSee(__('validation.required', ['attribute' => __('hr_employees.records.fields.job_title')]));

    expect($this->employee->experiences()->count())->toBe(0);
});

test('the owner adds rows to their own record but cannot touch saved ones', function () {
    $saved = $this->employee->educations()->create(['name' => 'Law', 'specialization' => '', 'degree' => 2, 'status' => 1]);

    $component = recordsTab($this->self, $this->employee, 'education')->assertSee(__('hr_employees.form_tabs.records.own_add_note'))
        ->call('addRow')->set('rows.1.name', 'Design')->set('rows.1.degree', '1')
        ->set('rows.0.name', 'Changed')->call('save')->assertHasNoErrors();

    expect($this->employee->educations()->orderBy('id')->pluck('name')->all())->toBe(['Law', 'Design']);

    $component->call('removeRow', 0)->assertNotFound();
    expect($saved->fresh())->not->toBeNull();
});

test('a colleague and an unrelated user are refused', function () {
    recordsTab($this->colleague, $this->employee, 'education')->assertNotFound();
    recordsTab(User::factory()->create()->fresh(), $this->employee, 'course')->assertNotFound();
});

test('an unknown kind is refused', function () {
    recordsTab($this->hr, $this->employee, 'relative')->assertNotFound();
});
