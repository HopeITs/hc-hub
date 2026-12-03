<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Desk\Cards;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Models\BoardMeetingAttendee;
use Modules\Hr\Models\BoardMeetingFollowUp;
use Modules\Hr\Support\Board\BoardAccess;

/**
 * Next board meeting, for the board only (BoardAccess::inMenu): when, in how
 * many days, whether the viewer is expected or excused, and the follow-up
 * rows of published minutes still waiting on them.
 */
final class BoardMeetingCard extends HrCard
{
    public function key(): string
    {
        return 'board-meeting';
    }

    public function allows(User $user): bool
    {
        return app(BoardAccess::class)->inMenu($user);
    }

    public function register(): ?string
    {
        return 'hr.board.meetings.index';
    }

    public function icon(): string
    {
        return 'cal';
    }

    public function size(): string
    {
        return 'M';
    }

    public function height(): int
    {
        return 3;
    }

    public function layout(): string
    {
        return 'agenda';
    }

    public function figures(User $user): array
    {
        $meeting = $this->next();

        if ($meeting === null) {
            return [];
        }

        $days = $this->daysTo($meeting);

        return [
            $this->figure(
                __('hr_board.meeting-number', ['number' => $meeting->number]),
                $days === 0 ? __('hr_board.tile.today') : trans_choice('hr_board.tile.days-left', $days, ['count' => $days]),
                'active',
            ),
        ];
    }

    protected function records(User $user, string $search): Collection
    {
        $rows = collect();
        $meeting = $this->next();

        if ($meeting !== null) {
            $mine = $user->employee_id === null ? null : BoardMeetingAttendee::query()
                ->where('board_meeting_id', $meeting->id)
                ->where('employee_id', $user->employee_id)
                ->first();
            $excused = $mine !== null && $mine->absence_request === BoardMeetingAttendee::REQUEST_APPROVED;

            $rows->push($this->shaped(
                $this->row(
                    'bm-'.$meeting->id,
                    __('hr_board.meeting-number', ['number' => $meeting->number]),
                    $meeting->starts_at->translatedFormat('l j F · H:i').($meeting->location ? ' · '.$meeting->location : ''),
                    $excused ? ['label' => __('hr_board.tile.excused'), 'tone' => 'neutral'] : null,
                    $this->link('hr.board.meetings.show', $meeting->id),
                ),
                lead: $this->day($meeting->starts_at, 'active'),
            ));
        }

        if ($user->employee_id === null) {
            return $rows;
        }

        BoardMeetingFollowUp::query()
            ->where('employee_id', $user->employee_id)
            ->where('status', BoardMeetingFollowUp::OPEN)
            ->whereHas('meeting', fn ($query) => $query->whereNotNull('published_at'))
            ->with('meeting')
            ->limit(3)
            ->get()
            ->each(fn (BoardMeetingFollowUp $row) => $rows->push($this->row(
                'bf-'.$row->id,
                (string) $row->topic,
                __('hr_board.meeting-number', ['number' => $row->meeting->number]),
                ['label' => __('hr_board.tile.my-follow-ups'), 'tone' => 'warn'],
                $this->link('hr.board.meetings.show', $row->board_meeting_id),
            )));

        return $rows;
    }

    private function next(): ?BoardMeeting
    {
        return BoardMeeting::query()->upcoming()->orderBy('starts_at')->first();
    }

    private function daysTo(BoardMeeting $meeting): int
    {
        return (int) CarbonImmutable::today()->diffInDays($meeting->starts_at->copy()->startOfDay());
    }
}
