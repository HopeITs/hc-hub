<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * Who or what holds an asset. Stored in `holder_type` on assets and custodies.
 */
enum HolderType: string
{
    use HasLabel;

    case Employee = 'employee';
    case Center = 'center';
    case Department = 'department';
    case Store = 'store';
}
