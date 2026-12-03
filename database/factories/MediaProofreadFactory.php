<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Models\MediaProofread;

/**
 * @extends Factory<MediaProofread>
 */
class MediaProofreadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => EmployeeFactory::new(),
            'original' => fake()->sentence(),
            'corrected' => fake()->sentence(),
        ];
    }
}
