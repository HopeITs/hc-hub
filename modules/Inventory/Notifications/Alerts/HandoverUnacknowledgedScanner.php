<?php

declare(strict_types=1);

namespace Modules\Inventory\Notifications\Alerts;

use App\Enums\NotificationPriority;
use App\Notifications\Alerts\AlertDispatcher;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Alerts\Scanner;
use App\Notifications\Alerts\WorkingCalendar;
use App\Notifications\EmployeeRecipients;
use App\Notifications\NotificationPayload;
use Carbon\CarbonImmutable;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\PermissionHolders;

/**
 * `inventory.handover_unacknowledged` (contracts §8, I18): an employee custody
 * the holder has not confirmed. More than 7 working days after the hand-over
 * (admin setting `inventory_handover_unacknowledged_days`) the holding
 * employee is reminded; more than 14 (`inventory_handover_escalate_days`) the
 * users who hold `inventory.assign` in the asset's city are told as well, and
 * the holder gets the second notice.
 *
 * Days are WorkingCalendar working days and the scan skips a non-working day
 * (alerts.md). The escalation fires only while the days are inside the
 * catch-up window (`escalation_catch_up_days`), so a hand-over that was
 * already old on the first scan keeps its reminder but is never escalated.
 *
 * Stage keys embed the hand-over's date, so a new hand-over of the same asset
 * starts again. Nobody is a "direct" recipient: a person who turned the
 * inventory category off hears nothing.
 */
final class HandoverUnacknowledgedScanner implements Scanner
{
    private const string Rule = 'inventory_handover';

    public function __construct(
        private WorkingCalendar $calendar,
        private NotificationSettings $settings,
        private AlertDispatcher $dispatcher,
        private EmployeeRecipients $employees,
        private PermissionHolders $holders,
    ) {}

    public function scan(CarbonImmutable $now): int
    {
        $today = $now->startOfDay();

        if (! $this->calendar->isWorkingDay($today)) {
            return 0;
        }

        $remindAfter = (int) $this->settings->get('inventory_handover_unacknowledged_days');
        $escalateAfter = (int) $this->settings->get('inventory_handover_escalate_days');
        $catchUp = (int) $this->settings->get('escalation_catch_up_days');

        $custodies = Custody::query()
            ->open()
            ->where('holder_type', HolderType::Employee->value)
            ->whereNull('acknowledged_at')
            ->whereNotNull('employee_id')
            ->where('handed_at', '<', $today->subDays($remindAfter))
            ->whereHas('asset')
            ->with('asset:id,asset_tag,city_id')
            ->get(['id', 'asset_id', 'employee_id', 'handed_at']);

        $users = $this->employees->usersFor($custodies->pluck('employee_id')->all());
        $sent = 0;
        /** @var array<int, list<int>> $assignersByCity one lookup per city in a scan */
        $assignersByCity = [];

        foreach ($custodies as $custody) {
            $days = $this->calendar->workingDaysBetween($custody->handed_at, $today);
            $holder = $users[(int) $custody->employee_id] ?? null;
            $asset = $custody->asset;

            if ($asset === null || $days <= $remindAfter) {
                continue;
            }

            $stage = $custody->handed_at->format('Ymd');
            $params = ['subject' => $asset->asset_tag, 'days' => (string) $days];

            if ($holder !== null) {
                $sent += $this->dispatcher->send(self::Rule, 'remind:'.$stage, $this->payload('reminder', NotificationPriority::Info, $params, $asset->id), [], [$holder]);
            }

            if ($days > $escalateAfter && $days <= $escalateAfter + $catchUp) {
                $assigners = $assignersByCity[(int) $asset->city_id] ??= $this->holders->inCity('inventory.assign', (int) $asset->city_id);
                $recipients = [...($holder === null ? [] : [$holder]), ...$assigners];
                $sent += $this->dispatcher->send(self::Rule, 'escalate:'.$stage, $this->payload('escalation', NotificationPriority::Important, $params, $asset->id), [], $recipients);
            }
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function payload(string $kind, NotificationPriority $priority, array $params, int $assetId): NotificationPayload
    {
        return $this->dispatcher->payload('inventory', $priority, 'notifications.alerts.inventory.handover.'.$kind, $params, 'inventory_asset', $assetId);
    }
}
