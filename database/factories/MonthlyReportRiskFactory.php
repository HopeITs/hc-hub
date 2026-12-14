<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\MonthlyReportRisk;
use Modules\Tracking\Models\Risk;

/**
 * @extends Factory<MonthlyReportRisk>
 */
class MonthlyReportRiskFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'risk_id' => Risk::factory(),
            'happened' => false,
        ];
    }
}
