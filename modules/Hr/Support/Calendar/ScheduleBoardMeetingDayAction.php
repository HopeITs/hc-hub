<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Calendar;

use App\Support\Modules\Contracts\CalendarDayAction;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;
use Modules\Hr\Support\Board\BoardAccess;

/**
 * Schedule a board meeting on the clicked day, for whoever manages the board.
 */
final class ScheduleBoardMeetingDayAction implements CalendarDayAction
{
    public function key(): string
    {
        return 'schedule-board-meeting';
    }

    public function label(): string
    {
        return __('hr_board.add-meeting');
    }

    public function icon(): string
    {
        return 'users';
    }

    public function allows(User $user): bool
    {
        return app(BoardAccess::class)->canManage($user);
    }

    public function href(CarbonImmutable $day): string
    {
        return route('hr.board.meetings.index', ['new' => 1, 'date' => $day->toDateString()]);
    }
}
