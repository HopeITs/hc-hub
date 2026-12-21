<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * The physical condition of an asset when handed out or taken back. Stored in `inventory_assets.condition` and the custody condition columns.
 */
enum AssetCondition: string
{
    use HasLabel;

    case New = 'new';
    case Good = 'good';
    case Fair = 'fair';
    case Poor = 'poor';
}
