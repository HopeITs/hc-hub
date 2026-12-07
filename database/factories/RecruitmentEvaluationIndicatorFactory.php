<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Hr\Models\RecruitmentEvaluationIndicator;

/**
 * @extends Factory<RecruitmentEvaluationIndicator>
 */
class RecruitmentEvaluationIndicatorFactory extends Factory
{
    /**
     * Only the NOT NULL columns without a database default (see
     * .ai/rules/seeders.md).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->slug(2),
            'scope' => 'general',
            'label_en' => fake()->words(2, true),
            'label_ar' => fake()->words(2, true),
            'sort_order' => fake()->numberBetween(100, 1000),
        ];
    }
}
