<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Livewire\Concerns\Checklists\ReadsChecklistLists;

/**
 * Stands in for HR checklists/index, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrChecklistsIndexPageHost extends Component
{
    use ReadsChecklistLists;
    use WithPagination;
}
