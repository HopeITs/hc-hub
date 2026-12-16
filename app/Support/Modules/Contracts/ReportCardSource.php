<?php

declare(strict_types=1);

namespace App\Support\Modules\Contracts;

use Closure;
use Modules\Core\Models\User;

/**
 * A module's cards for the reports place (hub navigation D3-D5): the one
 * page that lists every report and statistic of the system, one card per
 * report. Registered with ModuleRegistry::addReportCards() and read only
 * through App\Support\Reports\ReportCatalog.
 *
 * A card is a way in, never the gate: the page it opens keeps its own check,
 * and `allows` repeats that page's rule exactly, so a card never shows a page
 * its viewer could not already open.
 */
interface ReportCardSource
{
    /**
     * The module's name above its cards (a translation key), shown only when
     * two or more modules have cards for the viewer.
     */
    public function heading(): string;

    /**
     * The module's cards in display order: a key unique across every module
     * (lowercase letters and dashes), the route the card opens, its title
     * and one-line lead (translation keys), a sidebar icon
     * (resources/views/flux/icon/nav-*) and the rule that shows it.
     *
     * @return list<array{key: string, route: string, title: string, lead: string, icon: string, allows: Closure(User): bool}>
     */
    public function cards(): array;
}
