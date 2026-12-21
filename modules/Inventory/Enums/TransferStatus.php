<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * Where a transfer between cities or centers stands. Stored in `inventory_transfers.status`.
 */
enum TransferStatus: string
{
    use HasLabel;

    case Draft = 'draft';
    case InTransit = 'in_transit';
    case Received = 'received';
    case Cancelled = 'cancelled';
}
