<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums\Concerns;

use Illuminate\Support\Str;

/**
 * A translated label for a backed inventory enum case.
 *
 * Labels live in lang/{locale}/enums.php under `inventory`, then the snake_case
 * enum name, then the stored value, e.g. enums.inventory.asset_status.in_use.
 */
trait HasLabel
{
    /**
     * The label for this case in the current language.
     */
    public function label(): string
    {
        return __('enums.inventory.'.Str::snake(class_basename(static::class)).'.'.$this->value);
    }
}
