<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Modules\Hr\Models\Department;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;

/**
 * Who has an asset, as the register, the CSV export, the form and the show
 * page print it: the employee, the center, the department or the store.
 *
 * A center holder is the center on the open custody: AssignAsset does not
 * move the asset's own `center_id` (where it is registered; only a transfer
 * changes it). An asset marked center-held with no open custody (an imported
 * row) falls back to its registered center. The asset needs `employee` and
 * `center` loaded, plus the open custody's center (HolderRelations).
 */
final class AssetHolder
{
    /**
     * The eager loads that give name() the holding center of the open
     * custody, name columns only.
     *
     * @var list<string>
     */
    public const array HolderRelations = [
        'openCustody:id,asset_id,holder_type,center_id',
        'openCustody.center:id,name_en,name_ar',
    ];

    public static function name(Asset $asset): string
    {
        return match ($asset->holder_type) {
            HolderType::Employee => (string) ($asset->employee?->name ?: $asset->holder_label),
            HolderType::Center => (string) ($asset->openCustody->center->name ?? $asset->center?->name),
            HolderType::Department => $asset->department_id === null ? '' : Department::nameOf($asset->department_id),
            HolderType::Store => HolderType::Store->label(),
        };
    }
}
