<?php

declare(strict_types=1);

namespace App\Support\Modules\Contracts;

use Closure;
use Modules\Core\Models\User;

/**
 * A module's "New …" actions for App\Support\Desk\Shortcuts: the Ask bar and
 * the Desk tiles offer them beside the platform's own, so a module adds its
 * actions without growing the central list (hub-nav D15). Registered with
 * ModuleRegistry::addQuickActions().
 *
 * An action opens its route with ?quick=create, which presses that page's
 * own create button (data-quick-create); `direct: true` opens the route as it
 * is, for a create flow that is its own page. Shortcuts offers an action only
 * when its rule allows it AND the page it opens lets the viewer in.
 */
interface QuickActionSource
{
    /**
     * The module's actions in display order: a key unique across the whole
     * Desk (the item id is "a-<key>"), the route it opens, a Flux icon, a
     * label (translation key), who may take it, and whether the route is
     * opened as it is.
     *
     * @return list<array{key: string, route: string, icon: string, label: string, allows: Closure(User): bool, direct?: bool}>
     */
    public function actions(): array;
}
