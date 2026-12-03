<?php

declare(strict_types=1);

namespace App\Support\Modules\Contracts;

use Carbon\CarbonImmutable;
use Modules\Core\Models\User;

/**
 * One "add" a module offers from the calendar (calendar/index): an item in
 * the click-a-day menu and in the top Add dropdown, a plain link to a create
 * flow the module already has, carrying the clicked day when that page can
 * take it. Registered with ModuleRegistry::addCalendarDayAction().
 *
 * The action decides who may use it; the calendar never shows one whose
 * allows() says no.
 */
interface CalendarDayAction
{
    /**
     * The action's name in the page's markup: lowercase letters and dashes.
     */
    public function key(): string;

    /**
     * The menu item's text, translated.
     */
    public function label(): string;

    /**
     * A Heroicon name, drawn in front of the label.
     */
    public function icon(): string;

    public function allows(User $user): bool;

    /**
     * The page that starts the action for a day. The calendar asks once for
     * a placeholder day and swaps in the clicked one in the browser, so the
     * link must carry the day as its Y-m-d text and nowhere else.
     */
    public function href(CarbonImmutable $day): string;
}
