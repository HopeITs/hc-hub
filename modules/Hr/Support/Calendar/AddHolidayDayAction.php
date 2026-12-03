<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Calendar;

use App\Support\Modules\Contracts\CalendarDayAction;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;
use Modules\Hr\Models\Holiday;

/**
 * Add a holiday on the clicked day, for whoever may set holidays (HolidayPolicy).
 */
final class AddHolidayDayAction implements CalendarDayAction
{
    public function key(): string
    {
        return 'add-holiday';
    }

    public function label(): string
    {
        return __('hr_leave.calendar.holidays.add');
    }

    public function icon(): string
    {
        return 'sun';
    }

    public function allows(User $user): bool
    {
        return $user->can('create', Holiday::class);
    }

    public function href(CarbonImmutable $day): string
    {
        return route('hr.leave.holidays', ['new' => 1, 'date' => $day->toDateString()]);
    }
}
