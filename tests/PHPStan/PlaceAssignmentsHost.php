<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\RespondsToPlaceAssignments;

/**
 * Stands in for proposals/show and report-templates/show so PHPStan analyses
 * RespondsToPlaceAssignments. The pages are single-file Livewire components
 * inside Blade, which PHPStan cannot read. Never instantiated.
 */
abstract class PlaceAssignmentsHost extends Component
{
    use RespondsToPlaceAssignments;
}
