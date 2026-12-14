<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Leave;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppDatabaseChannel;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\NotificationPresenter;
use Illuminate\Notifications\Events\NotificationSending;
use Modules\Core\Models\User;
use Throwable;

/**
 * Work that waits on a manager who is on leave reaches the alternative they
 * named too, as a copy for information (hc-hr, decided 2026-12-02). Only
 * notices flagged copiesToLeaveCover travel: the manager's own notice, never
 * HR's copy of it, never pay or security notices. The copy carries the
 * original's words and no link, since the alternative decides nothing.
 *
 * Registered by method name (copy, not handle) from HrServiceProvider. It
 * never cancels the original: it always answers null.
 */
final class CopyToLeaveCover
{
    public function __construct(
        private readonly ManagerAbsence $absence,
        private readonly NotificationPresenter $presenter,
    ) {}

    public function copy(NotificationSending $event): ?bool
    {
        $notification = $event->notification;
        $user = $event->notifiable;

        if ($event->channel !== AppDatabaseChannel::class
            || ! $notification instanceof AppNotification
            || ! $notification->payload->copiesToLeaveCover
            || ! $user instanceof User
            || $user->employee === null) {
            return null;
        }

        try {
            $cover = $this->absence->coverFor($user->employee)?->account;

            if ($cover instanceof User && $cover->id !== $user->id) {
                $cover->notify(new AppNotification($this->copyOf($notification->payload, $user)));
            }
        } catch (Throwable $exception) {
            // A copy must never cost the manager the original.
            report($exception);
        }

        return null;
    }

    private function copyOf(NotificationPayload $original, User $manager): NotificationPayload
    {
        $data = ['key' => $original->key, 'params' => $original->params];

        return new NotificationPayload(
            kind: NotificationKind::Action,
            module: $original->module,
            priority: NotificationPriority::Info,
            key: 'hr_leave.notifications.cover_copy',
            params: [
                'employee' => ['localized' => [
                    'en' => (string) $manager->employee?->nameForLocale('en'),
                    'ar' => (string) $manager->employee?->nameForLocale('ar'),
                ]],
                'original' => ['localized' => [
                    'en' => $this->presenter->sentence($data, 'en'),
                    'ar' => $this->presenter->sentence($data, 'ar'),
                ]],
            ],
            subjectType: null,
            subjectId: null,
            actorId: $original->actorId,
        );
    }
}
