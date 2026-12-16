<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Modules\Hr\Models\Department;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;

/**
 * Who has an asset, as the register, the CSV export, the form and the show
 * page print it: the employee, the center, the department or the store.
 * The asset needs its `employee` and `center` relations loaded.
 */
final class AssetHolder
{
    public static function name(Asset $asset): string
    {
        return match ($asset->holder_type) {
            HolderType::Employee => (string) ($asset->employee?->name ?: $asset->holder_label),
            HolderType::Center => (string) $asset->center?->name,
            HolderType::Department => $asset->department_id === null ? '' : Department::nameOf($asset->department_id),
            HolderType::Store => HolderType::Store->label(),
        };
    }
}
