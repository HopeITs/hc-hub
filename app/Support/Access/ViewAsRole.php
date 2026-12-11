<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Role;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use WeakMap;

/**
 * "View as role": someone who holds several roles sees the hub, for a while,
 * exactly as one of them does (for testing), then goes back to all of them.
 *
 * The choice lives in the session only (SessionKey), so signing out ends it.
 * The ViewAsRole middleware narrows the signed-in user model for the request:
 * its loaded `roles` relation holds that one role (with the user's other
 * roles of the same meaning, see options()) and its `permissions`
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
        $chosen = $real->firstWhere('id', $roleId);

        if (! $chosen instanceof Role) {
            return null;
        }

        $kept = self::sameMeaning($chosen, $real);
        $role = self::shown($kept);

        self::$narrowed ??= new WeakMap;
        self::$narrowed[$user] = ['real' => $real, 'viewing' => $role];

        $user->setRelation('roles', $kept);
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

    /**
     * The roles the user can view as: their real roles, with the roles that
     * mean the same thing (HR's "super-admin" beside the hub's "Super Admin",
     * see RoleAliases) offered once, under the hub's name.
     *
     * @return Collection<int, Role>
     */
    public static function options(User $user): Collection
    {
        $real = self::realRoles($user);

        /** @var Collection<int, Role> */
        return $real
            ->map(fn (Role $role): Role => self::shown(self::sameMeaning($role, $real)))
            ->unique(fn (Role $role): mixed => $role->getKey())
            ->sortBy(fn (Role $role): string => self::label($role), SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * The role's name as people read it: a city HR role shows its city
     * ("HR-ALP" becomes "HR · Aleppo"), and HR's slug of a hub role shows
     * the hub's name ("general-manager" becomes "General Manager").
     */
    public static function label(Role $role): string
    {
        /** @var list<string> $hubNames */
        $hubNames = (array) config('access-control.role_aliases.'.$role->name, []);

        return self::nameLabel($hubNames === [] ? $role->name : (string) end($hubNames));
    }

    /**
     * A role name as people read it: a city HR role shows the city's own name
     * ("HR-ALP" becomes "HR · Aleppo"), or its code when no city has that slug.
     */
    public static function nameLabel(?string $role): string
    {
        if ($role === null || $role === '') {
            return '';
        }

        if (preg_match('/^HR-([A-Z]+)$/', $role, $m) !== 1) {
            return $role;
        }

        $cityName = City::nameOf(City::idsBySlug()[$m[1]] ?? null);

        return 'HR · '.($cityName !== '' ? $cityName : $m[1]);
    }

    /**
     * The role with the user's other roles that mean the same thing.
     *
     * @param  Collection<int, Role>  $real
     * @return Collection<int, Role>
     */
    private static function sameMeaning(Role $role, Collection $real): Collection
    {
        $aliases = app(RoleAliases::class);

        foreach (array_keys((array) config('access-control.role_aliases', [])) as $alias) {
            $names = $aliases->roleNames((string) $alias);

            if (in_array(strtoupper(trim($role->name)), $names, true)) {
                return $real->filter(fn (Role $other): bool => in_array(strtoupper(trim($other->name)), $names, true))->values();
            }
        }

        return new Collection([$role]);
    }

    /**
     * The one role a group of same-meaning roles is offered as: the hub's
     * name ("Super Admin") before HR's slug ("super-admin").
     *
     * @param  Collection<int, Role>  $roles
     */
    private static function shown(Collection $roles): Role
    {
        /** @var Role */
        return $roles->first(fn (Role $role): bool => $role->name !== strtolower($role->name)) ?? $roles->first();
    }
}
