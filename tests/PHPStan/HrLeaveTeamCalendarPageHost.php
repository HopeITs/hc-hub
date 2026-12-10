<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Leave\ManagesHolidayForm;
use Modules\Hr\Livewire\Concerns\Leave\ManagesLeaveRequestForm;
use Modules\Hr\Livewire\Concerns\Leave\ReadsTeamCalendar;

/**
 * Stands in for HR leave/team-calendar, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrLeaveTeamCalendarPageHost extends Component
{
    use ManagesHolidayForm;
    use ManagesLeaveRequestForm;
    use ReadsTeamCalendar;
}
