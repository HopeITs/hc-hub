<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

use Modules\Inventory\Enums\CategoryGroup;

/**
 * The Communication tab: the media team's equipment, one row per device.
 * Its words are read in the Media category group ("Camera" is a camera
 * body). It adds detail to an asset a city tab has (blank fields, notes,
 * past holders) and never moves it; a device no city tab lists is placed by
 * the row's own city and center, in stock. Its user column is history: the
 * named employee becomes a closed custody, never the current holder.
 *
 * The header names are ASSUMED (I10); confirm them against the real export.
 */
final class CommunicationProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Communication'];
    }

    /**
     * "Item" holds the product's name (the model), "Type" its kind (the
     * category) and "Group" the kind's family, read when Type is not a
     * category word. The second "City" (a summary table beside the list) is
     * not read.
     */
    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'brand', 'status', 'condition', 'holder', 'old_users', 'city', 'center', 'program', 'purchased_at',
                'entered_at', 'invoice_number', 'notes',
            ]),
            'category' => ['Type', 'Item Type', 'Category'],
            'category_group' => ['Group', 'Category Group'],
            'model' => [...self::Aliases['model'], 'Item'],
        ];
    }

    public function required(): array
    {
        return ['category', 'city'];
    }

    public function ignored(): array
    {
        return [...self::notRead(), 'Count of Body', 'City #2'];
    }

    public function keep(): array
    {
        return ['user', 'old user'];
    }

    public function categoryGroup(): CategoryGroup
    {
        return CategoryGroup::Media;
    }
}
