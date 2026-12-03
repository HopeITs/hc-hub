<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk;

use App\Support\Modules\Contracts\DestinationSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/**
 * The Media Requests pages of the sidebar: each page with the permission that
 * opens it and the group it sits in. A page whose route does not exist yet is
 * left out, so no link points nowhere. Labels are media_requests.*; `hero` is a
 * resources/views/flux/icon/nav-* icon, `icon` one of the Desk's own.
 */
final class MediaRequestsDestinations implements DestinationSource
{
    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    public function pages(): array
    {
        $can = fn (string ...$abilities): Closure => fn (User $user): bool => $user->canAny($abilities);

        $pages = [
            ['media-requests.index', 'nav', 'file', 'nav-file-plus', 'workspace', $can('media-requests.view-own')],
        ];

        $offered = [];

        foreach ($pages as $page) {
            [$route, $label, $icon, $hero, $group, $allows] = $page;

            if (Route::has($route)) {
                $offered[] = ['route' => $route, 'label' => 'media_requests.'.$label, 'icon' => $icon, 'hero' => $hero, 'group' => $group, 'allows' => $allows, 'bindsAdministrators' => false, 'under' => null];
            }
        }

        return $offered;
    }
}
