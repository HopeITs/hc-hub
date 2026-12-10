<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Statistics\ReadsStatisticsScope;

/**
 * Stands in for HR statistics/general, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrStatisticsGeneralPageHost extends Component
{
    use ReadsStatisticsScope;
}
