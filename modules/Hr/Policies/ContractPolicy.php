<?php

declare(strict_types=1);

namespace Modules\Hr\Policies;

use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractAmendmentStatus;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractAmendment;
use Modules\Hr\Support\Employees\HrAccess;

/**
 * Who may see and change a contract. Visibility follows Contract::visibleTo:
 * regional HR within its cities, a manager for their direct reports.
 */
class ContractPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('contracts.view');
    }

    public function view(User $user, Contract $contract): bool
    {
        return $user->can('contracts.view') && $this->isVisibleTo($user, $contract);
    }

    public function create(User $user): bool
    {
        return $user->can('contracts.create');
    }

    public function update(User $user, Contract $contract): bool
    {
        return $user->can('contracts.update') && $this->isVisibleTo($user, $contract);
    }

    public function manageAutoRenew(User $user, Contract $contract): bool
    {
        return HrAccess::isHr($user)
            && $user->can('contracts.update')
            && $this->isVisibleTo($user, $contract);
    }

    public function renew(User $user, Contract $contract): bool
    {
        return $user->can('contracts.create')
            && $contract->is_active
            && $contract->terminated_at === null
            && $this->isVisibleTo($user, $contract);
    }

    public function delete(User $user, Contract $contract): bool
    {
        return $user->can('contracts.delete') && $this->isVisibleTo($user, $contract);
    }

    /**
     * The printed contract carries the pay clause, so it needs pay access.
     */
    public function export(User $user, Contract $contract): bool
    {
        return $user->can('contracts.export')
            && HrAccess::canViewSalary($user)
            && $this->isVisibleTo($user, $contract);
    }

    public function amend(User $user, Contract $contract): bool
    {
        return $this->mayAmend($user, $contract)
            && $contract->canBeAmended()
            && ! $contract->amendments()
                ->whereIn('status', [ContractAmendmentStatus::Draft->value, ContractAmendmentStatus::Approved->value])
                ->exists();
    }

    public function decideAmendment(User $user, ContractAmendment $amendment): bool
    {
        return $amendment->isDraft()
            && $amendment->contract->canBeAmended()
            && $this->mayAmend($user, $amendment->contract);
    }

    public function discardAmendment(User $user, ContractAmendment $amendment): bool
    {
        return ! $amendment->isApplied() && $this->mayAmend($user, $amendment->contract);
    }

    /**
     * Attach the signed sheet, at any point after the amendment was drafted.
     */
    public function attachSignedAmendment(User $user, ContractAmendment $amendment): bool
    {
        return $this->mayAmend($user, $amendment->contract);
    }

    /**
     * See a contract's work days & hours card: whoever may read the contract,
     * the employee it is for, and their direct or technical manager.
     */
    public function viewWorkDays(User $user, Contract $contract): bool
    {
        return $this->view($user, $contract)
            || ($user->employee_id !== null && (int) $user->employee_id === (int) $contract->employee_id)
            || $this->managesContract($user, $contract);
    }

    /**
     * Move a contract's working days from a date on (ContractWorkPatterns),
     * while it is in force: HR of the contract's city and HR Syria (who edit
     * the contract), and the employee's direct or technical manager. Not an
     * amendment: which days is not a printed term, and the number of days
     * cannot change here.
     */
    public function changeWorkDays(User $user, Contract $contract): bool
    {
        // A termination dated later leaves it in force until then (R2-3b).
        if (! $contract->is_active || $contract->hasEndedByTermination()) {
            return false;
        }

        if (HrAccess::isHr($user)) {
            return $user->can('contracts.update') && $this->isVisibleTo($user, $contract);
        }

        return $this->managesContract($user, $contract);
    }

    /**
     * The user, as a manager (active role), holds today a position the
     * contract's position reports to, directly or technically. Never their
     * own contract.
     */
    private function managesContract(User $user, Contract $contract): bool
    {
        if (! HrAccess::isManager($user) || ! $user->employee_id || (int) $user->employee_id === (int) $contract->employee_id) {
            return false;
        }

        $held = array_map('intval', Contract::query()->activeNow()->where('employee_id', $user->employee_id)->pluck('position_id')->all());
        $position = $contract->position;

        return $held !== [] && $position !== null
            && (in_array((int) $position->direct_manager_id, $held, true)
                || in_array((int) $position->tech_manager_id, $held, true));
    }

    private function mayAmend(User $user, Contract $contract): bool
    {
        return HrAccess::isHr($user)
            && $user->can('contracts.amend')
            && $this->isVisibleTo($user, $contract);
    }

    private function isVisibleTo(User $user, Contract $contract): bool
    {
        return Contract::query()->whereKey($contract->getKey())->visibleTo($user)->exists();
    }
}
