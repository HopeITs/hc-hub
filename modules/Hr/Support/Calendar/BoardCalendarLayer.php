<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Calendar;

use App\Enums\StatusTone;
use App\Support\Modules\Contracts\CalendarLayerSource;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Support\Board\BoardAccess;

/**
 * The board's meetings on the calendar, for the people on the board (members,
 * the chair, the secretary) only: the meeting number, its time and a link to
 * it. A cancelled one is left off; one whose time has passed reads as held.
 */
final class BoardCalendarLayer implements CalendarLayerSource
{
    public function key(): string
    {
        return 'board';
    }

    public function label(): string
    {
        return __('hr_board.nav');
    }

    public function icon(): string
    {
        return 'user-group';
    }

    public function tone(): StatusTone
    {
        return StatusTone::Active;
    }

    public function leads(): bool
    {
        return false;
    }

    public function allows(User $user): bool
    {
        return app(BoardAccess::class)->canView($user);
    }

    /**
     * @return array<string, list<array{id: string, title: string, context: string|null, href: string|null}>>
     */
    public function between(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];

        $meetings = BoardMeeting::query()
            ->where('status', BoardMeeting::SCHEDULED)
            ->whereBetween('starts_at', [$from->startOfDay(), $to->endOfDay()])
            ->orderBy('starts_at')
            ->get();

        foreach ($meetings as $meeting) {
            $untimed = $meeting->isArchive() && $meeting->starts_at->format('H:i') === '00:00';

            $days[$meeting->starts_at->toDateString()][] = [
                'id' => 'board-'.$meeting->id,
                'title' => __('hr_board.meeting-number', ['number' => $meeting->number])
                    .($meeting->starts_at->isPast() ? ' · '.__('hr_board.status.held') : ''),
                'context' => $untimed ? null : $meeting->starts_at->format('H:i'),
                'href' => route('hr.board.meetings.show', $meeting->id),
            ];
        }

        return $days;
    }
}
