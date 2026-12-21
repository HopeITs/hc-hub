<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Alerts;

use App\Enums\NotificationPriority;
use App\Notifications\Alerts\AlertDispatcher;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\Scanner;
use App\Notifications\Alerts\WorkingCalendar;
use Carbon\CarbonImmutable;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\PermissionHolders;

/**
 * `inventory.transfer_stuck` (contracts §8, I18): a transfer still in transit
 * more than 14 working days after it was sent (admin setting
 * `inventory_transfer_stuck_days`). The user who sent it and the users who
 * hold `inventory.transfer` in the destination city are told, once: the stage
 * key embeds the day it was sent, so a transfer sent again starts again.
 * Working days, non-working days skipped, nobody a "direct" recipient (the
 * inventory category can be turned off).
 */
final class TransferStuckScanner implements Scanner
{
    private const string Rule = 'inventory_transfer_stuck';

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

        $threshold = (int) $this->settings->get('inventory_transfer_stuck_days');
        $sent = 0;

        $transfers = Transfer::query()
            ->where('status', TransferStatus::InTransit->value)
            ->whereNotNull('sent_at')
            ->where('sent_at', '<', $today->subDays($threshold))
            ->get(['id', 'reference', 'to_city_id', 'sent_by', 'sent_at']);

        foreach ($transfers as $transfer) {
            $days = $this->calendar->workingDaysBetween($transfer->sent_at, $today);

            if ($days <= $threshold) {
                continue;
            }

            $payload = $this->dispatcher->payload(
                'inventory',
                NotificationPriority::Important,
                'notifications.alerts.inventory.transfer_stuck',
                ['subject' => $transfer->reference, 'days' => (string) $days],
                'inventory_transfer',
                $transfer->id,
            );
            $recipients = [...($transfer->sent_by === null ? [] : [(int) $transfer->sent_by]), ...$this->holders->inCity('inventory.transfer', (int) $transfer->to_city_id)];

            $sent += $this->dispatcher->send(self::Rule, 'stuck:'.$transfer->sent_at->format('YmdHis'), $payload, [], $recipients);
        }

        return $sent;
    }
}
