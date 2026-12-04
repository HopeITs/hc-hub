<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;

/**
 * Which areas of the activity log a person may read: the one rule the
 * route, the sidebar and every query and action of the log page follow.
 * activity-log.view reads everything; without it, a module permission
 * below opens that module's own rows only (a media manager sees what
 * happened on media requests, nothing else).
 */
final class ActivityScope
{
    public const string FullPermission = 'activity-log.view';

    /**
     * Permission => the activity module it opens on the log.
     *
     * @var array<string, string>
     */
    private const array ModuleByPermission = [
        'media-requests.view-log' => 'media-requests',
    ];

    /**
     * Null: every module. An empty list: none, the log is closed.
     *
     * @return list<string>|null
     */
    public static function modulesFor(?User $user): ?array
    {
        if ($user === null) {
            return [];
        }

        if ($user->can(self::FullPermission)) {
            return null;
        }

        return array_values(array_filter(
            self::ModuleByPermission,
            fn (string $module, string $permission): bool => $user->can($permission),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    public static function allows(?User $user): bool
    {
        return self::modulesFor($user) !== [];
    }

    /**
     * Narrows a query on the activities table to the given modules.
     *
     * @param  Builder<Activity>  $query
     * @param  list<string>|null  $modules
     * @return Builder<Activity>
     */
    public static function apply(Builder $query, ?array $modules): Builder
    {
        return $modules === null ? $query : $query->whereIn('module', $modules);
    }
}
