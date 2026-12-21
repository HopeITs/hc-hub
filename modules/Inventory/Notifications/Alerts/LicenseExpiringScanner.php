<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Alerts;

use App\Enums\NotificationPriority;
use App\Notifications\Alerts\AlertDispatcher;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\Scanner;
use App\Notifications\Alerts\WorkingCalendar;
use Carbon\CarbonImmutable;
use Modules\Inventory\Models\License;
use Modules\Inventory\Support\PermissionHolders;

/**
 * `inventory.license_expiring` (contracts §8, I18): a licence 30 days and then
 * 7 days from its end (admin setting `inventory_license_expiring_days`, whole
 * calendar days) is announced to the users who hold `inventory.licenses.manage`
 * in its city; one with no city goes to the holders in any city.
 *
 * Each licence gets the stage it has reached, once: the smallest threshold
 * that its days left are within, so a licence first seen at 5 days gets the
 * 7-day alert only, and a renewed licence (a new `expires_at`) starts again
 * because the stage key embeds the end date. A licence that already ended is
 * not announced. The scan skips a non-working day (the next one catches up).
 * Reads `License::COLUMNS` only: the key is never selected, never sent.
 */
final class LicenseExpiringScanner implements Scanner
{
    private const string Rule = 'inventory_license_expiring';

    public function __construct(
        private WorkingCalendar $calendar,
        private NotificationSettings $settings,
        private AlertDispatcher $dispatcher,
        private PermissionHolders $holders,
    ) {}

    public function scan(CarbonImmutable $now): int
    {
        $today = $now->startOfDay();

        if (! $this->calendar->isWorkingDay($today)) {
            return 0;
        }

        $thresholds = array_map(intval(...), array_filter((array) $this->settings->get('inventory_license_expiring_days'), is_numeric(...)));
        sort($thresholds);

        if ($thresholds === []) {
            return 0;
        }

        $sent = 0;

        $licenses = License::query()
            ->expiringWithin(max($thresholds))
            ->get(['id', 'product', 'city_id', 'expires_at']);

        foreach ($licenses as $license) {
            $end = CarbonImmutable::parse($license->expires_at->toDateString());
            $daysLeft = (int) $today->diffInDays($end, false);
            $stage = collect($thresholds)->first(fn (int $threshold): bool => $daysLeft <= $threshold);

            if ($stage === null) {
                continue;
            }

            $payload = $this->dispatcher->payload(
                'inventory',
                $stage === $thresholds[0] ? NotificationPriority::Important : NotificationPriority::Info,
                'notifications.alerts.inventory.license_expiring',
                ['subject' => $license->product, 'days' => (string) $daysLeft, 'date' => ['date' => $end->toDateString()]],
                'inventory_license',
                $license->id,
            );
            $recipients = $license->city_id === null
                ? $this->holders->anywhere('inventory.licenses.manage')
                : $this->holders->inCity('inventory.licenses.manage', (int) $license->city_id);

            $sent += $this->dispatcher->send(self::Rule, $end->format('Ymd').':'.$stage, $payload, [], $recipients);
        }

        return $sent;
    }
}
