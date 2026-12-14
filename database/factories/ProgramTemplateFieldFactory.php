<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Tracking\Enums\ExtraFieldType;
use Modules\Tracking\Models\ProgramTemplate;
use Modules\Tracking\Models\ProgramTemplateField;

/**
 * @extends Factory<ProgramTemplateField>
 */
class ProgramTemplateFieldFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'program_template_id' => ProgramTemplate::factory(),
            'label_en' => 'Program field '.$number,
            'label_ar' => 'حقل البرنامج '.$number,
            'type' => ExtraFieldType::ShortText,
        ];
    }
}
