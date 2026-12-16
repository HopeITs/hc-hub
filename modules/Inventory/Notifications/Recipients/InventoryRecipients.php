<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Recipients;

use App\Models\Activity;
use App\Notifications\Recipients\ModuleRecipients;
use Modules\Inventory\Enums\HolderType;

/**
 * The recipient map of the `inventory` notification module (contracts §8).
 *
 * Only `inventory_asset.assigned` of an employee custody fans out (the
 * custody Actions log every other entry without notifying): the holding
 * employee is the person assigned, so they hear about it at Important
 * priority, and the actor is told when that employee has no login. The
 * asset's program manager is not told. A holder whose only inventory right
 * is `inventory.view-own` still passes RecipientFilter: the module's view
 * permissions are the three inventory view rights.
 */
final class InventoryRecipients extends ModuleRecipients
{
    /**
     * @return list<int>
     */
    public function assignedEmployeeIds(Activity $activity): array
    {
        if ($activity->event !== 'inventory_asset.assigned' || $this->changedTo($activity, 'holder_type') !== HolderType::Employee->value) {
            return [];
        }

        return $this->uniqueIds([$this->changedTo($activity, 'employee_id')]);
    }

    public function includesProgramManager(Activity $activity): bool
    {
        return false;
    }
}
