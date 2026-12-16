<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

use Modules\Inventory\Enums\Concerns\HasLabel;

/**
 * Where an asset stands in its life, from in use to sold. Stored in `inventory_assets.status`.
 */
enum AssetStatus: string
{
    use HasLabel;

    case InUse = 'in_use';
    case InStock = 'in_stock';
    case Broken = 'broken';
    case Missing = 'missing';
    case Disposed = 'disposed';
    case Sold = 'sold';

    /**
     * Whether the asset has left the organisation for good.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Disposed, self::Sold => true,
            default => false,
        };
    }

    /**
     * Whether the asset can be handed to a holder, or put on a transfer.
     */
    public function isAssignable(): bool
    {
        return $this === self::InStock;
    }
}
