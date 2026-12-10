<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Hr\Livewire\Concerns\Employees\ManagesEmployeeForm;
use Modules\Hr\Livewire\Concerns\Employees\PicksDraftPosition;

/**
 * Stands in for HR employees/form, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrEmployeeFormPageHost extends Component
{
    use ManagesEmployeeForm;
    use PicksDraftPosition;
    use WithFileUploads;
}
