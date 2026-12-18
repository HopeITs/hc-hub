<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

/**
 * The five city tabs (Aleppo, Damascus, Homs, Tartus, Latakia): one row per
 * device, the tab names the city.
 *
 * The header names are ASSUMED (the real export was not available when this
 * was written, I10). Confirm them against the real header row and edit
 * columns() or TabProfile::Aliases; nothing else changes. The buyer, price,
 * currency and sale date columns are read only for a Sold row (--approver).
 */
final class CityTabProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Aleppo', 'Damascus', 'Homs', 'Tartus', 'Latakia'];
    }

    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'category', 'brand', 'model', 'status', 'condition', 'holder', 'old_users', 'city', 'program',
                'handed_at', 'purchased_at', 'invoice_number', 'cpu', 'gpu', 'ram', 'hdd', 'ssd', 'buyer', 'price',
                'currency', 'sold_at', 'notes',
            ]),
            'center' => [...self::Aliases['center'], 'Location'],
        ];
    }

    public function required(): array
    {
        return ['category', 'status'];
    }

    public function ignored(): array
    {
        return self::RunningNumbers;
    }

    /**
     * The holder column is a person's name here, not a login.
     */
    public function keep(): array
    {
        return ['user', 'old user'];
    }

    public function isCityTab(): bool
    {
        return true;
    }
}
