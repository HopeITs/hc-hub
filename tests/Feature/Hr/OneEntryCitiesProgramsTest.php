<?php

use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;

/*
| One way in to programs and to cities (roadmap 3.6): HR's copy of the
| programs list leads to the hub's list, a program page leads to HR's
| staffing view of it. Cities have one page since hub-nav N09 (D19); it is
| covered by tests/Feature/CitiesPageTest.php.
*/

test('HR\'s programs list leads to the one programs list, under its old name', function () {
    $user = User::factory()->role('Super Admin')->create();

    expect(route('hr.settings.programs.index', absolute: false))->toBe('/hr/programs');

    $this->actingAs($user)->get('/hr/programs')->assertRedirect('/programs')->assertStatus(301);
});

test('a program page leads to its positions and headcount', function () {
    $user = User::factory()->role('Super Admin')->create(['employee_id' => Employee::factory()->create()->id])->fresh();
    $program = Program::factory()->create();

    $this->actingAs($user)->get(route('programs.show', $program))
        ->assertOk()
        ->assertSee('data-test="program-staffing-link"', false)
        ->assertSee('href="'.route('hr.settings.programs.show', $program).'"', false);

    $this->actingAs($user)->get(route('hr.settings.programs.show', $program))->assertOk();
});
