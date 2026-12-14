<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Employees;

use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\User;

/**
 * A new account's own first password (hc-hr, decided 2026-12-02): HR hands
 * it over on the first day, the person must change it at the first sign-in
 * (EnsurePasswordChanged), and it lapses unused after
 * access-control.temporary_password_days. Never one password shared by every
 * new account.
 */
final class TemporaryPassword
{
    /**
     * Twelve characters in three groups, easy to read out and type: no 0/o,
     * 1/l/i. About 60 bits, and it has to be changed at the first sign-in.
     */
    public static function generate(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $chars = '';

        for ($i = 0; $i < 12; $i++) {
            $chars .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return implode('-', str_split($chars, 4));
    }

    /**
     * Give the account a fresh temporary password (a new account, or one
     * still waiting on its first sign-in) and return it.
     */
    public function issue(User $user): string
    {
        $temporary = self::generate();

        $user->forceFill([
            'password' => Hash::make($temporary),
            'temporary_password' => $temporary,
            'temporary_password_expires_at' => now()->addDays((int) config('access-control.temporary_password_days', 14)),
            'must_change_password' => true,
        ])->save();

        return $temporary;
    }
}
