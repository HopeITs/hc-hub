<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\Tasks\ManagesTaskDelivery;
use Modules\Tracking\Livewire\Concerns\Tasks\MovesTask;

/**
 * Stands in for tasks/show.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class TaskDeliveryHost extends Component
{
    use ManagesTaskDelivery;
    use MovesTask;
}
