<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Tracking\Enums\BeneficiaryKind;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\MonthlyReportBeneficiary;

/**
 * @extends Factory<MonthlyReportBeneficiary>
 */
class MonthlyReportBeneficiaryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'kind' => BeneficiaryKind::Completed,
            'age_group' => '',
            'male' => 1,
            'female' => 1,
            'with_disability' => 0,
        ];
    }
}
