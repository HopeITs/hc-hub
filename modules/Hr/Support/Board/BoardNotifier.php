<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Board;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\RecipientFilter;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Throwable;

/**
 * Everything the board hears about its meetings, in the app: a meeting opened,
 * moved or cancelled, the reminder the day before, a member's request to be
 * absent, its answer and its withdrawal, the minutes, a reopening and the
 * follow-ups that wait on someone.
 *
 * The recipients are the board's own people (members, chair, secretary), who
 * hold no module view permission, so they are exempt from that check; a mute
 * of the board module still applies to the team-wide notices.
 */
final class BoardNotifier
{
    public const string MODULE = 'board';

    public const string SCHEDULED = 'scheduled';

    public const string RESCHEDULED = 'rescheduled';

    public const string CANCELLED = 'cancelled';

    public const string REMINDER = 'reminder';

    public const string ABSENCE_REQUESTED = 'absence_requested';

    public const string ABSENCE_APPROVED = 'absence_approved';

    public const string ABSENCE_REJECTED = 'absence_rejected';

    public const string ABSENCE_WITHDRAWN = 'absence_withdrawn';

    public const string MINUTES = 'minutes';

    public const string REOPENED = 'reopened';

    public const string FOLLOW_UP = 'follow_up';

    /**
     * Notices about the recipient alone: they reach them even when the board module is muted.
     */
    private const array DIRECT = [
        self::ABSENCE_REQUESTED, self::ABSENCE_APPROVED, self::ABSENCE_REJECTED,
        self::ABSENCE_WITHDRAWN, self::FOLLOW_UP,
    ];

    public function __construct(private RecipientFilter $filter) {}

    /**
     * Sends one notice about the meeting to each user, except whoever did it.
     *
     * @param  iterable<User>  $users
     * @return int how many were told
     */
    public function tell(iterable $users, string $kind, BoardMeeting $meeting, ?string $detail = null): int
    {
        $byId = collect($users)->filter()->keyBy('id');
        $ids = $byId->keys()->map(fn (int|string $id): int => (int) $id)->all();
        $direct = in_array($kind, self::DIRECT, true) ? $ids : [];
        $actorId = Auth::id() === null ? null : (int) Auth::id();
        $keep = $this->filter->apply($ids, self::MODULE, $actorId, $direct, $ids);

        $payload = $this->payload($kind, $meeting, $detail, $actorId);
        $sent = 0;

        foreach ($keep as $id) {
            try {
                $byId->get($id)?->notify(new AppNotification($payload));
                $sent++;
            } catch (Throwable $exception) {
                // A failed notification must never undo the change it reports.
                report($exception);
            }
        }

        return $sent;
    }

    public function payload(string $kind, BoardMeeting $meeting, ?string $detail = null, ?int $actorId = null): NotificationPayload
    {
        $key = $kind === self::CANCELLED && ($detail === null || $detail === '') ? 'cancelled_plain' : $kind;

        return new NotificationPayload(
            kind: $actorId === null ? NotificationKind::Alert : NotificationKind::Action,
            module: self::MODULE,
            priority: in_array($kind, [self::CANCELLED, self::RESCHEDULED, self::REMINDER, self::ABSENCE_REQUESTED, self::FOLLOW_UP], true)
                ? NotificationPriority::Important
                : NotificationPriority::Info,
            key: 'hr_board.notifications.'.$key,
            params: [
                'number' => (string) $meeting->number,
                'when' => ['datetime' => $meeting->starts_at->toIso8601String()],
                'detail' => (string) $detail,
            ],
            subjectType: null,
            subjectId: null,
            actorId: $actorId,
            link: ['route' => 'hr.board.meetings.show', 'parameters' => ['meeting' => $meeting->id]],
        );
    }
}
