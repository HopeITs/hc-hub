<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Modules\Core\Models\User;

/**
 * Sets the new password chosen on the reset page, once the password broker
 * has checked the emailed token. The password follows the same rules as
 * `php artisan user:create` (Password::defaults()). A password that fails them
 * leaves the token unused, so the person can try again from the same link.
 *
 * Until launch, hub:import-hr still overwrites users.password, so a reset
 * done here is lost on the next import.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        $validated = Validator::make($input, [
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ])->validate();

        $user->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();
    }
}
