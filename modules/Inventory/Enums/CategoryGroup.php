<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * The family an item category belongs to. Stored in `inventory_categories.group`.
 */
enum CategoryGroup: string
{
    use HasLabel;

    case It = 'it';
    case Network = 'network';
    case Security = 'security';
    case Media = 'media';
    case Accessory = 'accessory';
    case Other = 'other';
}
