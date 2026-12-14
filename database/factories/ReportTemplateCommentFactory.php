<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplateComment;

/**
 * @extends Factory<ReportTemplateComment>
 */
class ReportTemplateCommentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_template_id' => ReportTemplate::factory(),
            'user_id' => User::factory(),
            'body' => fake()->sentence(),
        ];
    }
}
