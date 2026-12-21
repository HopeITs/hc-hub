<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * Writes an imported asset's past holders as closed custodies (I10): the
 * employees a city tab's Old Users cell, or another tab's user column, names.
 * The sheets carry no dates for them, so each is handed and returned at
 * PastDate (before any real hand-over) by the importing account, with a note
 * that says so. A closed custody of the same employee is never written twice,
 * so a re-run, or another tab naming the same person, adds nothing.
 *
 * Only closed custodies are written here: the open one (the current holder)
 * always goes through AssignAsset, so invariants 1 and 2 hold.
 */
final class PastCustodyWriter
{
    /** The hand-over and return moment of a past custody whose dates are unknown. */
    public const string PastDate = '2000-01-01 00:00:00';

    /**
     * @param  list<int>  $employeeIds
     * @return int the closed custodies written
     */
    public function add(Asset $asset, array $employeeIds): int
    {
        if ($employeeIds === []) {
            return 0;
        }

        Gate::authorize('assign', $asset);

        $known = Custody::query()->where('asset_id', $asset->id)->whereNotNull('returned_at')
            ->whereIn('employee_id', $employeeIds)->pluck('employee_id')->all();
        $actorId = (int) Auth::id();
        $at = CarbonImmutable::parse(self::PastDate);
        $added = 0;

        foreach (array_diff($employeeIds, $known) as $employeeId) {
            Custody::query()->create([
                'asset_id' => $asset->id,
                'holder_type' => HolderType::Employee,
                'employee_id' => $employeeId,
                'handed_by' => $actorId,
                'handed_at' => $at,
                'condition_out' => AssetCondition::Good,
                'returned_at' => $at,
                'received_by' => $actorId,
                'notes' => __('inventory.import.past_custody_note'),
            ]);
            $added++;
        }

        return $added;
    }
}
