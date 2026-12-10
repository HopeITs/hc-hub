<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Tracking\Livewire\Concerns\AnnualPlans\EditsPlanUpdate;

/**
 * Stands in for annual-plans/update.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class PlanUpdateEditHost extends Component
{
    use EditsPlanUpdate;
    use WithFileUploads;
}
