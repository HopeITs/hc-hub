<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Core\Models\User;

/**
 * The accounts password reset looks people up in (config/auth.php,
 * providers.active_users). An account that may no longer sign in
 * (User::hasLostAccess()) is not found, so the password broker treats it as
 * an unknown email: it gets no reset link, and a link it already has (or one
 * imported from HR) cannot change its password.
 */
class ActiveAccountUserProvider extends EloquentUserProvider
{
    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        $user = parent::retrieveByCredentials($credentials);

        if ($user instanceof User && $user->hasLostAccess()) {
            return null;
        }

        return $user;
    }
}
