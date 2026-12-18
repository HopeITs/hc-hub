<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

/**
 * The Extra Laptops tab: laptops sold off, one sale per row. With
 * --approver each row becomes an asset (in stock first, if no tab has it)
 * taken out of the register by an approved Sold disposal; a row without its
 * buyer, price or currency waits as a pending sale record. Without
 * --approver nothing of the tab is written. A row with no type is a laptop.
 *
 * The header names are ASSUMED (I10); confirm them against the real export.
 */
final class ExtraLaptopsProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Extra Laptops'];
    }

    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'category', 'brand', 'model', 'condition', 'city', 'center', 'program', 'purchased_at',
                'invoice_number', 'cpu', 'gpu', 'ram', 'hdd', 'ssd', 'buyer', 'price', 'currency', 'notes',
            ]),
            'sold_at' => [...self::Aliases['sold_at'], 'Date', 'التاريخ'],
        ];
    }

    public function required(): array
    {
        return ['city'];
    }

    public function ignored(): array
    {
        return self::RunningNumbers;
    }

    public function defaultCategory(): string
    {
        return 'laptop';
    }

    public function sellsEveryRow(): bool
    {
        return true;
    }
}
