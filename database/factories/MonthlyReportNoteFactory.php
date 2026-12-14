<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\MonthlyReportNote;

/**
 * @extends Factory<MonthlyReportNote>
 */
class MonthlyReportNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_report_id' => MonthlyReport::factory(),
            'user_id' => User::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
