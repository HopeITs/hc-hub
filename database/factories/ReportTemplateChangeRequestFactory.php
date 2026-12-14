<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplateChangeRequest;

/**
 * `status` carries a database default (`open`), so the definition leaves it
 * to the database (.ai/rules/seeders.md).
 *
 * @extends Factory<ReportTemplateChangeRequest>
 */
class ReportTemplateChangeRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => ReportTemplate::factory(),
            'requested_by' => User::factory(),
            'body' => fake()->sentence(),
            'reason' => fake()->sentence(),
        ];
    }
}
