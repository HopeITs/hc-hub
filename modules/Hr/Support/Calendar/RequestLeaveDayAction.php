<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Calendar;

use App\Support\Modules\Contracts\CalendarDayAction;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;

/**
 * Request leave starting on the clicked day (the leave page opens its form with that day).
 */
final class RequestLeaveDayAction implements CalendarDayAction
{
    public function key(): string
    {
        return 'request-leave';
    }

    public function label(): string
    {
        return __('hr_leave.ui.new_request');
    }

    public function icon(): string
    {
        return 'calendar-days';
    }

    public function allows(User $user): bool
    {
        return $user->employee_id !== null && $user->can('leaves.create');
    }

    public function href(CarbonImmutable $day): string
    {
        return route('hr.leave.index', ['new' => 1, 'date' => $day->toDateString()]);
    }
}
