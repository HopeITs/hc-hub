<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\MonthlyReportFieldValue;
use Modules\Tracking\Models\ReportTemplateField;

/**
 * @extends Factory<MonthlyReportFieldValue>
 */
class MonthlyReportFieldValueFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'report_template_field_id' => ReportTemplateField::factory(),
            'label' => 'Extra field',
            'value' => fake()->word(),
        ];
    }
}
