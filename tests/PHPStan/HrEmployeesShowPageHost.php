<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Hr\Livewire\Concerns\Employees\ManagesBadgeForm;
use Modules\Hr\Livewire\Concerns\Employees\ManagesEmployeeProfile;
use Modules\Hr\Livewire\Concerns\Employees\ManagesEmployeeRecords;
use Modules\Hr\Livewire\Concerns\Employees\ReadsEmployeeProfile;

/**
 * Stands in for HR employees/show, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrEmployeesShowPageHost extends Component
{
    use ManagesBadgeForm;
    use ManagesEmployeeProfile;
    use ManagesEmployeeRecords;
    use ReadsEmployeeProfile;
    use WithFileUploads;
}
