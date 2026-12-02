<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Hr\Support\Inbox\WorkInbox;
use Modules\Hr\Support\Journeys\DeliveryLedger;
use Modules\Hr\Support\Leave\LeaveNotificationService;
use Modules\Hr\Support\Settings\HrAccess;
use Throwable;

/**
 * T3: once a week, each HR user hears how many decided leave requests still
 * wait for "Seen by HR" in their inbox, and how long the oldest has waited.
 * The count is the work inbox's own review rows, so the digest and the inbox
 * agree. Nothing waiting, nothing sent; at most one digest per user every
 * RepeatDays, so a rerun or retry sends nothing.
 */
class SendLeaveReviewDigestCommand extends Command
{
    public const LEDGER_KIND = 'leave-review-digest';

    private const RepeatDays = 6;

    protected $signature = 'leaves:review-digest';

    protected $description = 'Weekly digest to HR of decided leave requests still waiting for "Seen by HR"';

    public function handle(DeliveryLedger $ledger, WorkInbox $inbox): int
    {
        $sent = 0;
        $today = $ledger->today();

        User::query()->whereNotNull('employee_id')->orderBy('id')->each(function (User $user) use ($ledger, $inbox, $today, &$sent): void {
            if (! HrAccess::for($user)->isHr() || ! $user->can('leaves.review')) {
                return;
            }

            $waiting = $inbox->for($user)['rows']->filter(fn (array $row): bool => $row['source'] === 'leave' && $row['action'] === 'review');

            if ($waiting->isEmpty() || $this->sentRecently($user, $today->copy()->subDays(self::RepeatDays))) {
                return;
            }

            if ($ledger->claim(self::LEDGER_KIND, $user->id, [$user->id], $today) === []) {
                return;
            }

            $oldest = $waiting->min(fn (array $row): int => $row['since']?->getTimestamp() ?? PHP_INT_MAX);
            $days = $oldest === PHP_INT_MAX ? 0 : (int) now()->setTimestamp($oldest)->startOfDay()->diffInDays($today);

            try {
                $user->notify(new AppNotification(new NotificationPayload(
                    kind: NotificationKind::Action,
                    module: LeaveNotificationService::MODULE,
                    priority: NotificationPriority::Info,
                    key: 'hr_leave.review_backlog.digest',
                    params: ['count' => (string) $waiting->count(), 'days' => (string) $days],
                    subjectType: null,
                    subjectId: null,
                    link: ['route' => 'hr.inbox', 'parameters' => ['kind' => 'review']],
                )));
                $ledger->markDelivered(self::LEDGER_KIND, $user->id, [$user->id], $today);
                $sent++;
            } catch (Throwable $e) {
                $ledger->release(self::LEDGER_KIND, $user->id, [$user->id], $today);
                report($e);
            }
        });

        $this->components->info("Sent the leave review digest to {$sent} HR user(s).");

        return self::SUCCESS;
    }

    private function sentRecently(User $user, CarbonInterface $since): bool
    {
        return DB::table('notification_deliveries')
            ->where('kind', self::LEDGER_KIND)
            ->where('recipient_id', $user->id)
            ->where('local_date', '>', $since->toDateString())
            ->exists();
    }
}
