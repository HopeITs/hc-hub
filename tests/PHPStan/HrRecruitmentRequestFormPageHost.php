<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Recruitment\AuthorizesRecruitment;
use Modules\Hr\Livewire\Concerns\Recruitment\ManagesRecruitmentRequestForm;
use Modules\Hr\Livewire\Concerns\Recruitment\SubmitsRecruitmentRequests;

/**
 * Stands in for HR recruitment/requests/create and edit, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrRecruitmentRequestFormPageHost extends Component
{
    use AuthorizesRecruitment;
    use ManagesRecruitmentRequestForm;
    use SubmitsRecruitmentRequests;
}
