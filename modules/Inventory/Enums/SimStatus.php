<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * The state of a SIM line. Stored in `inventory_sim_lines.status`.
 */
enum SimStatus: string
{
    use HasLabel;

    case Active = 'active';
    case Hybrid = 'hybrid';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';
}
