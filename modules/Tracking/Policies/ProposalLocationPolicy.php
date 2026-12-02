<?php

declare(strict_types=1);

namespace Modules\Tracking\Policies;

use App\Support\Access\AccessScope;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Support\TrackingDuties;

/**
 * A location row is one entry on the Projects screen (Y-16, D-93), so the
 * abilities that gated a project gate the row, rule for rule:
 *
 * - besides holders of the `projects.*` permissions, the employee responsible
 *   for the row and the manager of its program answer for it
 *   (`TrackingDuties::ownedLocationIds()`) and may change what it delivers;
 * - nobody changes a row whose responsible has rejected the appointment;
 * - moving a row to another program or responsible stays a management
 *   decision (`projects.update`), never the responsible's;
 * - activating a row is MEAL confirming its report template (T33);
 * - rows are archived, never deleted.
 *
 * The permission keys stay `projects.*`: they name a screen and an ability,
 * not a table.
 *
 * Writing a row **as part of its proposal** (the proposal form, the link
 * wrappers) is a different act and still authorizes on the locked proposal
 * itself, not here, as it did before Y-16.
 */
class ProposalLocationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('projects.view');
    }

    public function view(User $user, ProposalLocation $location): bool
    {
        return $this->holds($user, 'projects.view', $location);
    }

    /**
     * Nothing creates a row on its own: a row exists because a proposal has
     * it (D-84, D-87), so the Projects screen offers no "New project" and the
     * proposal form is the only way in (`proposals.update`).
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Change what the row delivers. Nobody can once its responsible has
     * rejected the appointment.
     */
    public function update(User $user, ProposalLocation $location): bool
    {
        if ($location->isOwnerRejected()) {
            return false;
        }

        return $this->holds($user, 'projects.update', $location) || in_array($location->id, TrackingDuties::for($user)->ownedLocationIds(), true);
    }

    /**
     * Move the row to another program or responsible: a management decision,
     * not the responsible's. Locked for everyone once they have rejected.
     */
    public function reassign(User $user, ProposalLocation $location): bool
    {
        return ! $location->isOwnerRejected() && $this->holds($user, 'projects.update', $location);
    }

    /**
     * Reopen a closed row as a draft (contracts.md §3). The proposal side
     * decides, so this follows `proposals.update`, never `projects.update`.
     */
    public function reopenAsDraft(User $user, ProposalLocation $location): bool
    {
        return ! $location->isOwnerRejected() && $user->can('proposals.update');
    }

    /**
     * Activate an approved row: MEAL, by confirming its report template (T33).
     */
    public function activate(User $user, ProposalLocation $location): bool
    {
        return $user->can('report-templates.manage');
    }

    /**
     * Archive or restore the row.
     */
    public function delete(User $user, ProposalLocation $location): bool
    {
        return $this->holds($user, 'projects.delete', $location);
    }

    public function restore(User $user, ProposalLocation $location): bool
    {
        return false;
    }

    public function forceDelete(User $user, ProposalLocation $location): bool
    {
        return false;
    }

    /**
     * The permission everywhere, or on this row through an active scoped
     * grant: on the project the row took over, on its program or on its city
     * (the hub's access grants, which name a project by its own id). A row
     * loaded with only some of its columns is matched on the ones it carries.
     */
    private function holds(User $user, string $permission, ProposalLocation $location): bool
    {
        if ($user->can($permission)) {
            return true;
        }

        if (! AccessScope::enabled()) {
            return false;
        }

        $loaded = $location->getAttributes();

        return app(AccessScope::class)->grants($user, $permission, [
            'project' => isset($loaded['project_id']) ? (int) $loaded['project_id'] : null,
            'program' => isset($loaded['program_id']) ? (int) $loaded['program_id'] : null,
            'city' => isset($loaded['city_id']) ? (int) $loaded['city_id'] : null,
        ]);
    }
}
