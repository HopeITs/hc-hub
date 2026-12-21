<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

/**
 * The Extra Laptops tab: spare laptops offered for sale. A row whose "sold"
 * cell says it is no longer available is a sale: with --approver it becomes
 * an asset (in stock first, if no tab has it) taken out of the register by an
 * approved Sold disposal; a sale without its buyer, price or currency waits
 * as a pending sale record; without --approver it is deferred. A laptop
 * still available is placed in stock like any other tab's row. A row with no
 * type is a laptop.
 *
 * The header names are ASSUMED (I10); confirm them against the real export.
 */
final class ExtraLaptopsProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Extra Laptops'];
    }

    /**
     * "sold" says whether the laptop is still available; "sold to" names the
     * buyer. A price written with its sign ("$") carries its currency.
     */
    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'category', 'brand', 'model', 'condition', 'city', 'center', 'program', 'purchased_at', 'entered_at',
                'invoice_number', 'cpu', 'gpu', 'ram', 'hdd', 'ssd', 'price', 'currency', 'notes',
            ]),
            'buyer' => [...self::Aliases['buyer'], 'Sold To'],
            'sale_state' => ['Sold', 'Sale State', 'Availability'],
            'sold_at' => [...self::Aliases['sold_at'], 'Date', 'التاريخ'],
        ];
    }

    public function required(): array
    {
        return ['city'];
    }

    /**
     * "Done" is not read: whether it means "paid" or "handed to the buyer"
     * is an open decision (handoff).
     */
    public function ignored(): array
    {
        return [...self::notRead(), 'Done'];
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
