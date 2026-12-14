<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Task;

test('the activity log opens for the General Manager and is forbidden to Financial, Public Relations Manager and Team Member', function (string $role, int $status) {
    $this->actingAs(userWithRole($role))->get(route('activity.index'))->assertStatus($status);
})->with([
    'General Manager' => ['General Manager', 200],
    'Financial' => ['Financial', 403],
    'Public Relations Manager' => ['Public Relations Manager', 403],
    'Team Member' => ['Team Member', 403],
]);

test('a Managers user sees no add button on the project directory and may not create a project', function () {
    $manager = userWithRole('Managers');
    placeRowFrom(['name' => 'Existing clinic']);

    $this->actingAs($manager)->get(route('projects.index'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="create-project-button"')
        ->assertDontSeeText('Add center')
        ->assertDontSeeText('Add project')
        ->assertDontSeeText('New project');

    expect(Gate::forUser($manager)->allows('create', ProposalLocation::class))->toBeFalse();
    expect(fn () => Gate::forUser(userWithRole('Managers'))->authorize('create', ProposalLocation::class))
        ->toThrow(AuthorizationException::class);
});

test('a Team Member sees no create, edit or delete task controls on the task pages', function () {
    $employee = insertHrEmployee();
    $member = userWithRole('Team Member', $employee);
    $task = Task::factory()->create(['title' => 'Assigned work']);
    $task->taskAssignees()->delete();
    $task->taskAssignees()->create(['employee_id' => $employee]);

    $this->actingAs($member)->get(route('tasks.index'))
        ->assertOk()
        ->assertDontSeeHtml('data-test="create-task-button"');

    $this->actingAs($member)->get(route('tasks.show', $task))
        ->assertOk()
        ->assertSee('Assigned work')
        ->assertDontSeeHtml('data-test="task-edit-details-button"')
        ->assertDontSeeHtml('data-test="add-subtask-button"')
        ->assertDontSeeHtml('data-test="task-move-button"')
        ->assertDontSeeHtml('data-test="delete-task-button"');
});
