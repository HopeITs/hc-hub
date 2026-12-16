<?php

declare(strict_types=1);

namespace App\Support\Modules\Contracts;

use Closure;
use Modules\Core\Models\User;

/**
 * A module's cards for the one Settings place (hub navigation D21, built
 * like the reports place, D5): one card per organisation setting.
 * Registered with ModuleRegistry::addSettingCards() and read only through
 * App\Support\Settings\SettingCatalog.
 *
 * A sibling of ReportCardSource rather than a reuse of it: a setting may open
 * on one tab of a page (HR's reference tables), so its card carries the
 * route's parameters, which the frozen report card shape has no room for.
 *
 * A card is a way in, never the gate: the page it opens keeps its own check,
 * and `allows` repeats that page's (or tab's) rule exactly, so a card never
 * shows a setting its viewer could not already open.
 */
interface SettingCardSource
{
    /**
     * The module's name above its cards (a translation key), shown only when
     * two or more modules have cards for the viewer.
     */
    public function heading(): string;

    /**
     * The module's cards in display order: a key unique across every module
     * (lowercase letters and dashes), the route the card opens and its
     * parameters, its title and one-line lead (translation keys), a sidebar
     * icon (resources/views/flux/icon/nav-*) and the rule that shows it.
     *
     * @return list<array{key: string, route: string, parameters: array<string, string|int>, title: string, lead: string, icon: string, allows: Closure(User): bool}>
     */
    public function cards(): array;
}
