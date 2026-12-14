<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplateWatcher;

/**
 * `can_comment` carries a database default, so the definition leaves it to
 * the database (.ai/rules/seeders.md); use `commenter()` for one who comments.
 *
 * @extends Factory<ReportTemplateWatcher>
 */
class ReportTemplateWatcherFactory extends Factory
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

    public function commenter(): static
    {
        return $this->state(['can_comment' => true]);
    }
}
