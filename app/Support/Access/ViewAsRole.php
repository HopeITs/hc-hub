<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Role;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\User;
use WeakMap;

/**
 * "View as role": someone who holds several roles sees the hub, for a while,
 * exactly as one of them does (for testing), then goes back to all of them.
 *
 * The choice lives in the session only (SessionKey), so signing out ends it.
 * The ViewAsRole middleware narrows the signed-in user model for the request:
 * its loaded `roles` relation holds that one role and its `permissions`
 * relation is empty, so every hasRole(), can() and @can follows the chosen
 * role alone. Nothing is written to the database, and users.active_role_id
 * (display only) is untouched. It can only narrow: the role must be one the
 * user really holds, checked against the database on every request.
 *
 * The real roles of a narrowed model are kept here, beside the model, for the
 * few places that must ask what the person really holds (the profile menu,
 * the two-factor rule).
 */
final class ViewAsRole
{
    public const string SessionKey = 'view_as_role_id';

    /**
     * The real roles and the viewed role of each narrowed user model.
     *
     * @var WeakMap<User, array{real: Collection<int, Role>, viewing: Role}>|null
     */
    private static ?WeakMap $narrowed = null;

    /**
     * Narrow the user model to the role with this id, when the user really
     * holds it. Returns the role, or null when they do not (nothing changes).
     */
    public static function narrow(User $user, int $roleId): ?Role
    {
        self::restore($user);

        /** @var Collection<int, Role> $real */
        $real = $user->roles()->orderBy('name')->get();
        $role = $real->firstWhere('id', $roleId);

        if (! $role instanceof Role) {
            return null;
        }

        self::$narrowed ??= new WeakMap;
        self::$narrowed[$user] = ['real' => $real, 'viewing' => $role];

        $user->setRelation('roles', new Collection([$role]));
        $user->setRelation('permissions', new Collection);

        return $role;
    }

    /**
     * Undo a narrowing made earlier on this very model (a long-lived model,
     * as in tests): its relations are read afresh next time.
     */
    public static function restore(User $user): void
    {
        if (self::$narrowed === null || ! isset(self::$narrowed[$user])) {
            return;
        }

        unset(self::$narrowed[$user]);
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');
    }

    /**
     * The role this user model is being viewed as, or null for all their roles.
     */
    public static function viewing(?User $user): ?Role
    {
        if ($user === null || self::$narrowed === null) {
            return null;
        }

        return self::$narrowed[$user]['viewing'] ?? null;
    }

    /**
     * The roles the user really holds, whatever role they are viewed as.
     *
     * @return Collection<int, Role>
     */
    public static function realRoles(User $user): Collection
    {
        if (self::$narrowed !== null && isset(self::$narrowed[$user])) {
            return self::$narrowed[$user]['real'];
        }

        /** @var Collection<int, Role> */
        return $user->loadMissing('roles')->roles->sortBy('name')->values();
    }
}
