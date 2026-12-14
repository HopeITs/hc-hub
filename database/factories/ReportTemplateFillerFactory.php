<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplateFiller;

/**
 * `is_main` carries a database default, so the definition leaves it to the
 * database (.ai/rules/seeders.md); use `main()` for the main filler.
 *
 * @extends Factory<ReportTemplateFiller>
 */
class ReportTemplateFillerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => ReportTemplate::factory(),
            'user_id' => User::factory(),
        ];
    }

    public function main(): static
    {
        return $this->state(['is_main' => true]);
    }
}
