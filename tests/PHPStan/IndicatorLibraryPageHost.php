<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithPagination;
use Modules\Tracking\Livewire\Concerns\IndicatorLibrary\ListsLibraryEntries;
use Modules\Tracking\Livewire\Concerns\IndicatorLibrary\ManagesLibraryEntryForm;

/**
 * Stands in for indicator-library/index.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class IndicatorLibraryPageHost extends Component
{
    use ListsLibraryEntries;
    use ManagesLibraryEntryForm;
    use WithPagination;
}
