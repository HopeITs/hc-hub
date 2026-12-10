<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Contracts\ManagesContractForm;

/**
 * Stands in for HR contracts/form and contract-amendments/form, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrContractFormPageHost extends Component
{
    use ManagesContractForm;
}
