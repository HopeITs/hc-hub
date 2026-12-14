<?php

use App\Models\Activity;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\OffboardingJourney;
use Modules\Hr\Support\Journeys\OffboardingJourneys;
use Modules\Tracking\Enums\ProjectStatus;
use Modules\Tracking\Enums\TaskStatus;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Support\EmployeeOpenWork;

/*
| A departure asks for the person's Tracking work to be handed over: the open
| projects they are responsible for, their open tasks and the active programs
| they manage. HR reads it through the module registry (HandoverSource).
*/

beforeEach(function () {
    $this->leaver = insertHrEmployee(firstNameEn: 'Rami', lastNameEn: 'Nasser');
});

/**
 * An open (or closed) project place the employee is responsible for.
 */
function handoverPlace(int $employeeId, ProjectStatus $status = ProjectStatus::Active): ProposalLocation
{
    return Activity::withoutRecording(fn (): ProposalLocation => placeRowFrom([
        'name' => 'Winter Shelter Aleppo',
        'status' => $status,
        'user_id' => $employeeId,
    ]));
}

function handoverTask(int $employeeId, TaskStatus $status = TaskStatus::Todo): Task
{
    $task = Task::factory()->create(['title' => 'Send the distribution list', 'status' => $status]);
    $task->taskAssignees()->create(['employee_id' => $employeeId]);

    return $task;
}

/**
 * The departure's steps, keyed by step, for a journey started today.
 *
 * @return Collection<string, array<string, mixed>>
 */
function departureSteps(int $employeeId): Collection
{
    $journey = OffboardingJourney::query()->forceCreate([
        'employee_id' => $employeeId,
        'contract_id' => null,
        'trigger' => 'manual',
        'started_at' => now(),
    ]);

    return collect(app(OffboardingJourneys::class)->steps(Employee::query()->findOrFail($employeeId), $journey))->keyBy('key');
}

test('the open work lists the projects, tasks and programs still in the person\'s name', function () {
    $place = handoverPlace($this->leaver);
    $task = handoverTask($this->leaver);
    $program = Program::factory()->create(['name' => 'Water Program', 'manager_id' => $this->leaver, 'is_active' => true]);

    $work = app(EmployeeOpenWork::class)->openWorkFor($this->leaver);

    expect(array_column($work, 'url'))->toBe([
        route('projects.show', $place),
        route('tasks.show', $task),
        route('programs.show', $program),
    ])->and(array_column($work, 'kind'))->toBe([
        __('projects.handover.place'),
        __('projects.handover.task'),
        __('projects.handover.program'),
    ])->and($work[1]['label'])->toBe('Send the distribution list');
});

test('finished and inactive work is not listed, nor somebody else\'s', function () {
    handoverPlace($this->leaver, ProjectStatus::Closed);
    handoverTask($this->leaver, TaskStatus::Done);
    Program::factory()->create(['manager_id' => $this->leaver, 'is_active' => false]);
    handoverTask(insertHrEmployee());

    expect(app(EmployeeOpenWork::class)->openWorkFor($this->leaver))->toBe([]);
});

test('a departure asks first for the work to be handed over, and it must be done', function () {
    handoverTask($this->leaver);
    handoverPlace($this->leaver);

    $steps = departureSteps($this->leaver);

    expect($steps->keys()->first())->toBe('handover')
        ->and($steps['handover']['state'])->toBe(OffboardingJourneys::STATE_TODO)
        ->and($steps['handover']['owner'])->toBe('manager')
        ->and($steps['handover']['data']['outstanding'])->toBe(2)
        ->and(OffboardingJourneys::requiredKeys($steps->values()->all()))->toContain('handover');
});

test('once everything names somebody else, the handover step drops away', function () {
    $task = handoverTask($this->leaver);
    $task->taskAssignees()->where('employee_id', $this->leaver)->update(['employee_id' => insertHrEmployee(firstNameEn: 'Huda')]);

    $steps = departureSteps($this->leaver);

    expect($steps->has('handover'))->toBeFalse()
        ->and(OffboardingJourneys::requiredKeys($steps->values()->all()))->not->toContain('handover');
});

test('the exit journey on the profile links each piece of work to hand over', function () {
    $task = handoverTask($this->leaver);
    departureSteps($this->leaver);

    Livewire::actingAs(userWithRole('Super Admin'))
        ->test('hr::employees.journeys', ['employeeId' => $this->leaver])
        ->assertSee(__('hr_journeys.offboarding.steps.handover'))
        ->assertSee(trans_choice('hr_journeys.offboarding.handover_outstanding', 1))
        ->assertSeeHtml('href="'.route('tasks.show', $task).'"')
        ->assertSee('Send the distribution list');
});
