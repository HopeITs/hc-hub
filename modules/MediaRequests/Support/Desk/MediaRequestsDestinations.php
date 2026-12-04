<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk;

use App\Support\Modules\Contracts\DestinationSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaLists;

/**
 * The Media Requests pages of the sidebar: each page with the rule that opens
 * it (the same rule as its route and its page) and the group it sits in. The
 * team's pages sit with the user's own requests in My Work; the activity log
 * with the administration. A page whose route does not exist is left out, so
 * no link points nowhere. Labels are full keys of the module's lang files;
 * `hero` is a resources/views/flux/icon/nav-* icon, `icon` one of the Desk's own.
 */
final class MediaRequestsDestinations implements DestinationSource
{
    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    public function pages(): array
    {
        $can = fn (string ...$abilities): Closure => fn (User $user): bool => $user->canAny($abilities);
        $policy = fn (string $ability): Closure => fn (User $user): bool => $user->can($ability, MediaRequest::class);

        $pages = [
            ['media-requests.index', 'media_requests.nav', 'file', 'nav-file-plus', 'workspace', $can('media-requests.view-own')],
            ['media-requests.approvals', 'media_requests_lists.approvals.title', 'check', 'nav-list-checks', 'workspace', fn (User $user): bool => app(MediaLists::class)->canHaveItems($user)],
            ['media-requests.board', 'media_requests_lists.board.title', 'grid', 'nav-folder-kanban', 'workspace', $policy('viewTeam')],
            ['media-requests.drive', 'media_requests_drive.title', 'file', 'nav-paperclip', 'workspace', $can('media-requests.view-own')],
            ['media-requests.proofreader', 'media_requests_proofreader.title', 'check', 'nav-file-pen', 'workspace', $can('media-requests.view-own')],
            ['media-requests.pack', 'media_requests_reports.pack.title', 'folder', 'nav-folder-open', 'workspace', $policy('create')],
            ['media-requests.stats', 'media_requests_reports.stats.title', 'chart', 'nav-chart-line', 'workspace', $policy('viewTeam')],
            ['media-requests.log', 'media_requests_reports.log.title', 'list', 'nav-file-clock', 'administration', $policy('viewLog')],
        ];

        $offered = [];

        foreach ($pages as [$route, $label, $icon, $hero, $group, $allows]) {
            if (Route::has($route)) {
                $offered[] = ['route' => $route, 'label' => $label, 'icon' => $icon, 'hero' => $hero, 'group' => $group, 'allows' => $allows, 'bindsAdministrators' => false, 'under' => null];
            }
        }

        return $offered;
    }
}
