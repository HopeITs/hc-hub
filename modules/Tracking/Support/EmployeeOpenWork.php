<?php

declare(strict_types=1);

namespace Modules\Tracking\Support;

use App\Support\Modules\Contracts\HandoverSource;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\Program;
use Modules\Tracking\Enums\ProjectStatus;
use Modules\Tracking\Enums\TaskStatus;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Task;

/**
 * What a departing person still holds in Tracking: the open projects they are
 * responsible for, the open tasks they are on and the active programs they
 * manage. A departure lists it under "Hand over their work"; once each record
 * names somebody else, the list is empty and the step drops away.
 */
final class EmployeeOpenWork implements HandoverSource
{
    /**
     * @return list<array{kind: string, label: string, url: string}>
     */
    public function openWorkFor(int $employeeId): array
    {
        return [...$this->places($employeeId), ...$this->tasks($employeeId), ...$this->programs($employeeId)];
    }

    /**
     * @return list<array{kind: string, label: string, url: string}>
     */
    private function places(int $employeeId): array
    {
        return ProposalLocation::query()
            ->whereIn('proposal_locations.status', ProjectStatus::openValues())
            ->where('responsible_employee_id', $employeeId)
            ->with(['centers', 'city:id,name_en,name_ar', 'program:id', 'proposal:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (ProposalLocation $row): array => [
                'kind' => __('projects.handover.place'),
                'label' => $row->headline(),
                'url' => route('projects.show', $row),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{kind: string, label: string, url: string}>
     */
    private function tasks(int $employeeId): array
    {
        return Task::query()
            ->whereHas('taskAssignees', fn (Builder $assignee) => $assignee->where('employee_id', $employeeId))
            ->where('status', '!=', TaskStatus::Done->value)
            ->orderBy('due_date')
            ->orderBy('id')
            ->get(['id', 'title'])
            ->map(fn (Task $task): array => [
                'kind' => __('projects.handover.task'),
                'label' => $task->title,
                'url' => route('tasks.show', $task),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{kind: string, label: string, url: string}>
     */
    private function programs(int $employeeId): array
    {
        return Program::query()
            ->where('manager_id', $employeeId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'slug'])
            ->map(fn (Program $program): array => [
                'kind' => __('projects.handover.program'),
                'label' => $program->name,
                'url' => route('programs.show', $program),
            ])
            ->values()
            ->all();
    }
}
