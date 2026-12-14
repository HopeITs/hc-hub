<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| The team chart draws a photo ID card for each person holding a seat, a
| vacant card for each open seat, a toggle that opens a manager's team, and
| the pan / zoom canvas around the tree.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->viewer = User::factory()->create();
    $this->viewer->givePermissionTo(Permission::findOrCreate('positions.view', 'web'));
    $this->viewer = $this->viewer->fresh();

    $this->boss = Position::factory()->create(['max_emp' => 1, 'exist_emp' => 1, 'is_active' => true, 'direct_manager_id' => null]);
    $this->report = Position::factory()->create(['max_emp' => 2, 'exist_emp' => 0, 'is_active' => true, 'direct_manager_id' => $this->boss->id]);

    $this->person = Employee::factory()->create(['first_name_en' => 'Layla', 'last_name_en' => 'Haddad', 'username' => 'layla.haddad']);
    Contract::factory()->for($this->person)->create(['position_id' => $this->boss->id]);
});

test('a person holding a seat gets a card with their name linking to their page', function () {
    Livewire::actingAs($this->viewer)->test('hr::positions.team')
        ->assertSeeHtml('data-team-position="'.$this->boss->id.'"')
        ->assertSeeHtml('data-team-person')
        ->assertSee('Layla')
        ->assertSee('Haddad')
        ->assertSeeHtml(e(route('hr.employees.show', 'layla.haddad')));
});

test('an open seat gets a vacant card, and a manager gets a toggle for the team', function () {
    Livewire::actingAs($this->viewer)->test('hr::positions.team')
        ->assertSeeHtml('data-team-position="'.$this->report->id.'"')
        ->assertSeeHtml('data-open-seats')
        ->assertSee(__('hr_positions.team.vacant'))
        ->assertSeeHtml('tc-toggle')
        ->assertSee(trans_choice('hr_positions.team.reports', 1, ['count' => 1]));
});

test('the canvas carries its zoom, fit and expand controls', function () {
    Livewire::actingAs($this->viewer)->test('hr::positions.team')
        ->assertSeeHtml('x-data="teamChart"')
        ->assertSee(__('hr_positions.team.fit'))
        ->assertSee(__('hr_positions.team.expand_all'))
        ->assertSee(__('hr_positions.team.collapse_all'))
        ->assertSee(__('hr_positions.team.compact_view'));
});

test('a card carries a message button beside the link to the profile, never on your own card', function () {
    $chart = fn () => Livewire::actingAs($this->viewer)->test('hr::positions.team');

    config(['chat.enabled' => false]);
    $chart()->assertDontSeeHtml('data-chat-with="'.$this->person->id.'"');

    config(['chat.enabled' => true]);
    $holder = User::factory()->create(['employee_id' => $this->person->id]);
    $chart()->assertSeeHtml('data-chat-with="'.$this->person->id.'"')
        ->assertSeeHtml(e(route('hr.employees.show', 'layla.haddad')));

    $holder->givePermissionTo('positions.view');
    Livewire::actingAs($holder->fresh())->test('hr::positions.team')
        ->assertSee('Layla')
        ->assertDontSeeHtml('data-chat-with="'.$this->person->id.'"');
});
