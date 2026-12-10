<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\AnnualPlans\EditsActivityPlan;

/**
 * Stands in for annual-plans/plan.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class ActivityPlanEditHost extends Component
{
    use EditsActivityPlan;
}
