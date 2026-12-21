<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use Modules\Inventory\Models\Asset;

/**
 * A device named in a line of text on the hub (a work item, a search row, a
 * timeline entry): its category, then brand and model. Never a price, an
 * invoice or a holder. The asset must carry `category_id`, `brand` and
 * `model` and have its category loaded.
 */
final class DeviceLabel
{
    public static function of(Asset $asset): string
    {
        return implode(' · ', array_filter([
            $asset->category?->name,
            trim($asset->brand.' '.$asset->model),
        ], fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
