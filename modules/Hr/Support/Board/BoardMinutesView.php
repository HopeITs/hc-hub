<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Board;

use Illuminate\Support\Collection;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Models\BoardMeetingAttendee;

/**
 * What the printed minutes are made of, in the order of the board's own sheet.
 */
class BoardMinutesView
{
    /**
     * @return array{meeting: BoardMeeting, present: Collection<int, non-falsy-string>, online: Collection<int, non-falsy-string>, absent: Collection<int, non-falsy-string>, draft: bool, fileName: string}
     */
    public static function data(BoardMeeting $meeting): array
    {
        $meeting->load(['sections', 'followUps.employee', 'attendees.employee']);

        $names = fn (array $statuses): Collection => $meeting->attendees
            ->whereIn('status', $statuses)
            ->map(fn (BoardMeetingAttendee $attendee): ?string => $attendee->employee?->name)
            ->filter()->sort()->values();

        return [
            'meeting' => $meeting,
            'present' => $names([BoardMeetingAttendee::PRESENT, BoardMeetingAttendee::ONLINE]),
            'online' => $names([BoardMeetingAttendee::ONLINE]),
            'absent' => $names([BoardMeetingAttendee::ABSENT]),
            'draft' => ! $meeting->isPublished(),
            'fileName' => self::fileName($meeting),
        ];
    }

    /**
     * The name a saved copy of the minutes is given (the browser's "save as PDF").
     */
    public static function fileName(BoardMeeting $meeting): string
    {
        return sprintf('board-minutes-%s-%s.pdf', str_pad((string) $meeting->number, 3, '0', STR_PAD_LEFT), $meeting->starts_at->format('Ymd'));
    }
}
