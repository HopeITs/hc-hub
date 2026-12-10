<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\Programs\ManagesProgramPlans;
use Modules\Tracking\Livewire\Concerns\Programs\ManagesProgramResults;

/**
 * Stands in for programs/show.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class ProgramPlansResultsHost extends Component
{
    use ManagesProgramPlans;
    use ManagesProgramResults;
}
