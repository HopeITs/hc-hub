<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Livewire\WithPagination;
use Modules\Hr\Livewire\Concerns\Recruitment\AuthorizesRecruitment;
use Modules\Hr\Livewire\Concerns\Recruitment\ManagesApplicantBulk;
use Modules\Hr\Livewire\Concerns\Recruitment\ReadsApplicants;

/**
 * Stands in for HR recruitment/applicants/index, with every trait that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class its HR traits are never
 * analysed. Never instantiated.
 */
abstract class HrApplicantsIndexPageHost extends Component
{
    use AuthorizesRecruitment;
    use ManagesApplicantBulk;
    use ReadsApplicants;
    use WithPagination;
}
