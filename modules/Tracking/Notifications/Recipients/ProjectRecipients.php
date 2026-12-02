<?php

declare(strict_types=1);

namespace Modules\Tracking\Notifications\Recipients;

use App\Enums\NotificationPriority;
use App\Models\Activity;
use App\Notifications\Recipients\ModuleRecipients;
use Modules\Core\Models\Program;
use Modules\Hr\Models\Contract;
use Modules\Tracking\Models\Project;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Support\Locations\ProjectSuccessor;
use Modules\Tracking\Support\MealCoverage;

/**
 * Places (Y-16, D-93: a location row stands where a project stood, and the
 * events keep their `project.*` names, which name an event, not a table):
 * the responsible employee is direct; Managers watch; approved / closed is ★,
 * and a deleted place is critical. Decisions on the owner assignment go
 * straight to whoever made it and to the program manager; a rejection is
 * important for them, and reaches the top level when a program manager
 * is the one rejecting.
 *
 * An owner change is logged under `responsible_employee_id` on a row and
 * under `owner_employee_id` on a project; activities from before that column
 * was renamed (roadmap 1.9) carry it as `user_id`. All three are read.
 *
 * An owner change is logged under `owner_employee_id`; activities from before
 * the column rename (roadmap 1.9) carry it as `user_id` and are read too.
 */
final class ProjectRecipients extends ModuleRecipients
{
    public function directEmployeeIds(Activity $activity): array
    {
        return $this->uniqueIds([
            $this->ownerOf($activity),
            ...$this->idsFromProperty($activity, 'employee_ids'),
            $this->changedFrom($activity, 'responsible_employee_id') ?? $this->changedFrom($activity, 'owner_employee_id') ?? $this->changedFrom($activity, 'user_id'),
            ...($this->isAssignmentDecision($activity) || $this->isFundingMilestone($activity) ? $this->programManagerEmployeeIds($activity) : []),
            ...($this->isFundingMilestone($activity) ? [MealCoverage::mealManagerEmployeeId()] : []),
            ...$this->topLevelEmployeeIds($activity),
        ]);
    }

    public function directUserIds(Activity $activity): array
    {
        return $this->isAssignmentDecision($activity) ? $this->uniqueIds([$activity->properties['assigned_by'] ?? null]) : [];
    }

    public function assignedEmployeeIds(Activity $activity): array
    {
        return $this->uniqueIds([match ($activity->event) {
            'project.owner_changed' => $this->changedTo($activity, 'responsible_employee_id') ?? $this->changedTo($activity, 'owner_employee_id') ?? $this->changedTo($activity, 'user_id'),
            'project.created' => $this->ownerOf($activity),
            default => null,
        }]);
    }

    public function watcherRoles(Activity $activity): array
    {
        return $this->isFundingMilestone($activity) ? ['Managers', 'Public Relations Manager'] : ['Managers'];
    }

    public function isKeyEvent(Activity $activity): bool
    {
        return $activity->event === 'project.deleted'
            || $activity->event === 'project.approved'
            || ($activity->event === 'project.status_changed' && in_array($this->changedTo($activity, 'status'), ['approved', 'closed'], true));
    }

    public function priority(Activity $activity): NotificationPriority
    {
        return match (true) {
            $activity->event === 'project.assignment_rejected' => NotificationPriority::Important,
            $activity->event === 'project.deleted' => NotificationPriority::Critical,
            $this->isKeyEvent($activity) => NotificationPriority::Important,
            default => NotificationPriority::Info,
        };
    }

    /**
     * Whoever the place is on: the row's responsible employee. An activity
     * stored before the backfill re-pointed it still names the project, and
     * the row that took it over answers for it (Y-16, D-94).
     */
    private function ownerOf(Activity $activity): ?int
    {
        if ($activity->subject_type === 'proposal_location') {
            return ProposalLocation::ownerEmployeeIdFor($activity->subject_id);
        }

        $row = app(ProjectSuccessor::class)->rowFor((int) $activity->subject_id);

        return $row === null
            ? Project::ownerEmployeeIdFor($activity->subject_id)
            : $row->responsible_employee_id;
    }

    /**
     * Program managers (those named in programs.manager_id) have nobody above
     * them but the top level, so the top level hears only when one of them rejects being put in charge —
     * never about an acknowledgement or any other rejection.
     *
     * @return list<int>
     */
    private function topLevelEmployeeIds(Activity $activity): array
    {
        if ($activity->event !== 'project.assignment_rejected') {
            return [];
        }

        $rejecters = $this->idsFromProperty($activity, 'employee_ids');

        if (! Program::query()->whereIn('manager_id', $rejecters)->exists()) {
            return [];
        }

        return Contract::topLevelEmployeeIds();
    }

    /**
     * A project reached `approved` or `active` (T08): the program manager,
     * the MEAL Manager and the Public Relations Manager hear it with the owner.
     */
    private function isFundingMilestone(Activity $activity): bool
    {
        return in_array($activity->event, ['project.approved', 'project.activated'], true);
    }

    private function isAssignmentDecision(Activity $activity): bool
    {
        return in_array($activity->event, ['project.assignment_acknowledged', 'project.assignment_rejected', 'project.assignment_unblocked'], true);
    }

    /**
     * The manager of the project's program (programs.manager_id).
     *
     * @return list<int>
     */
    private function programManagerEmployeeIds(Activity $activity): array
    {
        $managerId = $activity->program_id === null ? null : Program::query()->whereKey($activity->program_id)->value('manager_id');

        return $this->uniqueIds([$managerId]);
    }
}
