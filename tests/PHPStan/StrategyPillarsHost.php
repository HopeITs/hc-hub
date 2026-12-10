<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\Strategies\ManagesStrategicPillars;

/**
 * Stands in for strategies/show.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class StrategyPillarsHost extends Component
{
    use ManagesStrategicPillars;
}
