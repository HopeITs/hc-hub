<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Recruitment\AuthorizesRecruitment;
use Modules\Hr\Livewire\Concerns\Recruitment\ManagesJobOfferForm;
use Modules\Hr\Livewire\Concerns\Recruitment\ResolvesJobOffers;

/**
 * Stands in for HR recruitment/offers/form, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrJobOfferFormPageHost extends Component
{
    use AuthorizesRecruitment;
    use ManagesJobOfferForm;
    use ResolvesJobOffers;
}
