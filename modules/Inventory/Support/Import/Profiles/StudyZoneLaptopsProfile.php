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

    public function columns(): array
    {
        return [
            ...self::pick([
                'serial', 'category', 'brand', 'model', 'status', 'condition', 'old_users', 'city', 'center', 'program',
                'purchased_at', 'invoice_number', 'cpu', 'gpu', 'ram', 'hdd', 'ssd', 'notes',
            ]),
            'holder' => [...self::Aliases['holder'], 'Student', 'Student Name', 'Beneficiary', 'الطالب', 'المستفيد'],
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

    public function keep(): array
    {
        return ['user', 'old user'];
    }

    public function defaultCategory(): string
    {
        return 'laptop';
    }
}
