<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * How an asset leaves the organisation. Stored in `inventory_disposals.type`.
 */
enum DisposalType: string
{
    use HasLabel;

    case Sold = 'sold';
    case Disposed = 'disposed';
    case Lost = 'lost';
}
