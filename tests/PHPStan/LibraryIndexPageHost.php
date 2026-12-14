<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\ManagesNarrativeBank;

/**
 * Stands in for report-templates/library/index and admin/narrative-questions,
 * the two pages that use ManagesNarrativeBank.
 *
 * The real pages are single-file Livewire components inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class LibraryIndexPageHost extends Component
{
    use ManagesNarrativeBank;
}
