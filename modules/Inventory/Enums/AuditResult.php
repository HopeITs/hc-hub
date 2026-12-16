<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * What an audit found for one asset. Stored in `inventory_audit_items.result`.
 */
enum AuditResult: string
{
    use HasLabel;

    case Found = 'found';
    case Missing = 'missing';
    case Damaged = 'damaged';
}
