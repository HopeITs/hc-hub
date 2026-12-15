<?php

declare(strict_types=1);

namespace Modules\Tracking\Policies;

use App\Support\Access\AccessScope;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Support\TrackingDuties;

/**
 * A location row is a center inside its proposal (project removal,
 * 2026-12-09): it is seen and managed from the proposal page's Centers
 * section, never on a page of its own.
 *
 * - Seeing a center follows seeing its proposal (`ProposalPolicy::view`).
 * - Besides holders of `proposals.manage-centers`, the employee responsible
 *   for the row and the manager of its program answer for it
 *   (`TrackingDuties::ownedLocationIds()`) and may change what it delivers.
 * - Stopping a center (or one of its HR centers) is for
 *   `proposals.manage-centers` holders and the program's manager, not the
 *   responsible.
 * - Moving a row to another responsible stays a management decision
 *   (`proposals.manage-centers`), never the responsible's.
 * - Nobody changes a row whose responsible has rejected the appointment.
 *
 * Writing a row **as part of its proposal** (the proposal form, the link
 * wrappers) is a different act and still authorizes on the proposal itself,
 * not here.
 */
class ProposalLocationPolicy
{
    /**
     * Whether the user may see centers at all: the holders of a permission
     * that opens a proposal. A reviewer or a responsible reaches their own
     * proposal's centers through `view`.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('proposals.view') || $user->can('proposals.view-funded');
    }

    /**
     * A center is seen wherever its proposal is.
     */
    public function view(User $user, ProposalLocation $location): bool
    {
        $proposal = $this->proposalOf($location);

        return $proposal !== null && Gate::forUser($user)->allows('view', $proposal);
    }

    /**
     * Nothing creates a row on its own: a row exists because a proposal has
     * it (D-84, D-87), so the proposal form is the only way in
     * (`proposals.update`).
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Change what the row delivers (joined date, sectors, working week).
     * Nobody can once its responsible has rejected the appointment.
     */
    public function update(User $user, ProposalLocation $location): bool
    {
        if ($location->isOwnerRejected()) {
            return false;
        }

        return $this->holds($user, 'proposals.manage-centers', $location) || in_array($location->id, TrackingDuties::for($user)->ownedLocationIds(), true);
    }

    /**
     * Stop a center, or one of its HR centers, from a date (or clear that
     * date): `proposals.manage-centers` holders and the manager of the row's
     * program, never the responsible alone. Locked once the responsible has
     * rejected the appointment.
     */
    public function stop(User $user, ProposalLocation $location): bool
    {
        if ($location->isOwnerRejected()) {
            return false;
        }

        return $this->holds($user, 'proposals.manage-centers', $location) || $this->managesProgramOf($user, $location);
    }

    /**
     * Move the row to another responsible: a management decision, not the
     * responsible's. Locked for everyone once they have rejected.
     */
    public function reassign(User $user, ProposalLocation $location): bool
    {
        return ! $location->isOwnerRejected() && $this->holds($user, 'proposals.manage-centers', $location);
    }

    /**
     * The proposal the row belongs to, loaded explicitly so a row read in a
     * list never lazy loads it.
     */
    private function proposalOf(ProposalLocation $location): ?Proposal
    {
        if ($location->proposal_id === null) {
            return null;
        }

        $location->loadMissing('proposal');

        return $location->proposal;
    }

    /**
     * Whether the user's HR employee manages the row's program.
     */
    private function managesProgramOf(User $user, ProposalLocation $location): bool
    {
        return $location->program_id !== null
            && in_array((int) $location->program_id, $user->managedProgramIds(), true);
    }

    /**
     * The permission everywhere, or on this row through an active scoped
     * grant: on the project, which is the row itself since Y-18 (the hub's
     * access grants name it by the row's id), on its program or on its city.
     * A row loaded with only some of its columns is matched on the ones it
     * carries.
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
            'project' => isset($loaded['id']) ? (int) $loaded['id'] : null,
            'program' => isset($loaded['program_id']) ? (int) $loaded['program_id'] : null,
            'city' => isset($loaded['city_id']) ? (int) $loaded['city_id'] : null,
        ]);
    }
}
