<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use App\Support\Modules\Contracts\DestinationSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\Transfer;

/**
 * The Inventory pages of the sidebar: each page with the rule that opens it
 * (the same rule as its route and its page) and the group it sits in. A page
 * whose route does not exist is left out, so no link points nowhere. Labels
 * are full keys of the module's lang files; `hero` is a
 * resources/views/flux/icon/nav-* icon, `icon` one of the Desk's own.
 */
final class InventoryDestinations implements DestinationSource
{
    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    public function pages(): array
    {
        $can = fn (string ...$abilities): Closure => fn (User $user): bool => $user->canAny($abilities);

        $pages = [
            ['inventory.overview', 'inventory.nav', 'grid', 'nav-tags', 'workspace', $can('inventory.view-own')],
            ['inventory.mine', 'inventory.mine.nav', 'grid', 'nav-square-check-big', 'workspace', $can('inventory.view-own')],
            ['inventory.assets.index', 'inventory.assets.nav', 'grid', 'nav-layers', 'workspace', fn (User $user): bool => $user->can('viewAny', Asset::class)],
            ['inventory.transfers.index', 'inventory.transfers.nav', 'grid', 'nav-arrow-left-right', 'workspace', fn (User $user): bool => $user->can('viewAny', Transfer::class)],
            ['inventory.sims.index', 'inventory.sims.nav', 'grid', 'nav-network', 'workspace', fn (User $user): bool => $user->can('viewAny', SimLine::class)],
            ['inventory.licenses.index', 'inventory.licenses.nav', 'grid', 'nav-shield-check', 'workspace', fn (User $user): bool => $user->can('viewAny', License::class)],
            ['inventory.audits.index', 'inventory.audits.nav', 'grid', 'nav-list-checks', 'workspace', fn (User $user): bool => $user->can('viewAny', Audit::class)],
            ['inventory.disposals.index', 'inventory.disposals.nav', 'grid', 'nav-file-check', 'workspace', fn (User $user): bool => $user->can('viewAny', Disposal::class)],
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
