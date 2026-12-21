<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

/**
 * The Study Zone Laptops tab: laptops lent to Study Zone students. It adds
 * custody history to a laptop (each named user who matches one employee
 * becomes a closed custody, others a note) and never hands it over or moves
 * it. A laptop no city tab lists is placed by the row's city and center, in
 * stock. A row with no type is a laptop.
 *
 * The header names are ASSUMED (I10); confirm them against the real export.
 */
final class StudyZoneLaptopsProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Study Zone Laptops'];
    }

    /**
     * "Laptop" holds the laptop's name (the model). The tab lists the old
     * user, city and center, then the new user, city and center under the
     * same header names: the second City / Center (where the laptop is now)
     * place it, the first ones are not read; both users are past holders.
     */
    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'category', 'brand', 'status', 'condition', 'old_users', 'program', 'purchased_at', 'entered_at',
                'invoice_number', 'cpu', 'gpu', 'ram', 'hdd', 'ssd', 'notes',
            ]),
            'model' => [...self::Aliases['model'], 'Laptop'],
            'holder' => [...self::Aliases['holder'], 'New User', 'Student', 'Student Name', 'Beneficiary', 'الطالب', 'المستفيد'],
            'city' => ['City #2', 'New City'],
            'center' => ['Center #2', 'New Center'],
        ];
    }

    public function required(): array
    {
        return ['city'];
    }

    public function ignored(): array
    {
        return [...self::notRead(), 'City', 'Center', 'Shipping'];
    }

    public function keep(): array
    {
        return ['user', 'old user', 'new user'];
    }

    public function defaultCategory(): string
    {
        return 'laptop';
    }
}
