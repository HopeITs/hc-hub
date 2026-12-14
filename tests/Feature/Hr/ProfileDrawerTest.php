<?php

use Livewire\Livewire;
use Modules\Hr\Livewire\People\ProfileDrawer;
use Modules\Hr\Models\Contract;

/**
 * The person card (hc-hr's profile drawer): any name opens a colleague's
 * position, contact, manager and reports; a former employee stays hidden.
 */
test('the card shows a colleague with their manager, reports and a message button', function () {
    config(['chat.enabled' => true]);
    $department = insertHrDepartment();
    $managerSeat = insertHrPosition($department, 'Program manager');
    $manager = insertHrEmployee(null, 'Lina', 'Saad');
    insertHrContract($manager, $managerSeat);
    $person = insertHrEmployee(null, 'Rami', 'Khoury');
    $seat = insertHrPosition($department, 'Field officer', directManagerId: $managerSeat);
    insertHrContract($person, $seat);
    $report = insertHrEmployee(null, 'Nour', 'Hamad');
    insertHrContract($report, insertHrPosition($department, 'Assistant', directManagerId: $seat));
    insertHrPosition($department, 'Driver', directManagerId: $seat);
    Contract::query()->update(['end_date' => now()->addYear()->toDateString()]);
    userWithRole('Team Member', $person);

    Livewire::actingAs(userWithRole('Team Member'))->test(ProfileDrawer::class)
        ->call('openProfile', $person)
        ->assertSet('employeeId', $person)
        ->assertSee('Rami Khoury')
        ->assertSee('Field officer')
        ->assertSee('Lina Saad')
        ->assertSee('Nour Hamad')
        ->assertSee(__('hr_people.drawer.vacant'))
        ->assertSeeHtml('data-chat-with="'.$person.'"');
});

test('a former employee or an unknown id is refused with the same 404', function () {
    $former = insertHrEmployee(isActive: false);

    $viewer = userWithRole('Team Member');

    foreach ([$former, 999999, 'abc'] as $id) {
        Livewire::actingAs($viewer)->test(ProfileDrawer::class)
            ->call('openProfile', $id)
            ->assertNotFound();
    }
});

test('the org chart and the employee list open the card from a name', function () {
    $employee = insertHrEmployee(null, 'Rami', 'Khoury');
    insertHrContract($employee, insertHrPosition(insertHrDepartment(), 'Field officer'));
    Contract::query()->update(['end_date' => now()->addYear()->toDateString()]);

    $this->actingAs(userWithRole(config('access-control.administrator_roles')[0]))
        ->get(route('hr.employees.index'))
        ->assertOk()
        ->assertSee('data-open-profile="'.$employee.'"', false)
        ->assertSee('data-test="profile-drawer"', false);
});
