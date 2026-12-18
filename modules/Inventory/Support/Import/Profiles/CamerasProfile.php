<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

use Modules\Inventory\Enums\CategoryGroup;

/**
 * The Cameras tab: security cameras and recorders. Only device columns are
 * read. Every credential-looking column (user, password, pass, login, PIN)
 * and every account column (e-mail, account, the device's IP or MAC address)
 * is dropped by CsvReader before a row exists, so no such value reaches the
 * database, the report or the log. The device's place in the building is
 * kept as a note. A row with no type is a security camera.
 *
 * The header names are ASSUMED (I10); confirm them against the real export.
 */
final class CamerasProfile extends TabProfile
{
    public function tabs(): array
    {
        return ['Cameras'];
    }

    public function columns(): array
    {
        return [
            ...self::pick(['serial', 'category', 'brand', 'model', 'status', 'condition', 'city', 'center', 'program', 'purchased_at', 'invoice_number', 'notes']),
            'category' => [...self::Aliases['category'], 'Camera Type'],
            'location' => ['Location', 'Place', 'Position', 'Installed At', 'Mounted At', 'الموقع', 'مكان التركيب'],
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

    public function drop(): array
    {
        return ['email', 'e-mail', 'mail', 'gmail', 'account', 'ip', 'mac', 'البريد', 'الإيميل', 'الحساب'];
    }

    public function categoryGroup(): CategoryGroup
    {
        return CategoryGroup::Security;
    }

    public function defaultCategory(): string
    {
        return 'security-camera';
    }
}
