<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may see and decide a disposal request (contracts §4, I13). Everything
 * is checked against the city of the asset (AssetAccess). Requesting a
 * disposal is an ability of the asset (AssetPolicy::requestDisposal).
 *
 * Only holders of `inventory.approve-disposal` approve (today the General
 * Manager and Super Admin), and never their own request: there is no Gate
 * before callback, so this check is the rule, and DecideDisposal repeats it.
 */
class DisposalPolicy
{
    public function __construct(private readonly AssetAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.dispose')
            || $this->access->allowsSomewhere($user, 'inventory.approve-disposal');
    }

    public function view(User $user, Disposal $disposal): bool
    {
        $cityId = $disposal->cityId();

        return $this->access->allows($user, 'inventory.dispose', $cityId)
            || $this->access->allows($user, 'inventory.approve-disposal', $cityId);
    }

    /**
     * Approve or reject: an approver of the asset's city who did not make the request.
     */
    public function approve(User $user, Disposal $disposal): bool
    {
        return $disposal->requested_by !== (int) $user->getKey()
            && $this->access->allows($user, 'inventory.approve-disposal', $disposal->cityId());
    }

    /**
     * The price of a sale: managers of the asset's city and its approvers.
     */
    public function viewPrice(User $user, Disposal $disposal): bool
    {
        $cityId = $disposal->cityId();

        return $this->access->allows($user, 'inventory.manage', $cityId)
            || $this->access->allows($user, 'inventory.approve-disposal', $cityId);
    }

    /**
     * Read a supporting document back: sale papers carry the price, so the
     * viewers of the price, and the user who made the request (who filed
     * the papers themselves).
     */
    public function viewFiles(User $user, Disposal $disposal): bool
    {
        return $this->view($user, $disposal)
            && ($this->viewPrice($user, $disposal) || $disposal->requested_by === (int) $user->getKey());
    }

    /**
     * Attach or remove a supporting document: whoever may request the
     * disposal of that asset. Whether the request is still pending is
     * checked by DisposalFiles under a lock.
     */
    public function attachFile(User $user, Disposal $disposal): bool
    {
        return $this->access->allows($user, 'inventory.dispose', $disposal->cityId());
    }
}
