<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Livewire\Concerns\Positions\ManagesPositionForm;

/**
 * Stands in for HR positions/index, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrPositionsIndexPageHost extends Component
{
    use ManagesPositionForm;
    use WithPagination;
}
