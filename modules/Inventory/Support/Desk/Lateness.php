<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\WorkingCalendar;
use Carbon\CarbonInterface;

/**
 * Whether a waiting item is late by the same rule the alert scanners use
 * (I18): more working days since it began than the admin setting allows. The
 * "Waiting on me" sources mark such an item urgent.
 */
final class Lateness
{
    public function __construct(
        private readonly WorkingCalendar $calendar,
        private readonly NotificationSettings $settings,
    ) {}

    /**
     * @param  string  $setting  a notification setting holding a number of working days
     */
    public function exceeds(?CarbonInterface $since, string $setting): bool
    {
        return $since !== null && $this->calendar->workingDaysBetween($since, now()) > (int) $this->settings->get($setting);
    }
}
