<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Models\MediaAssistantLog;

/**
 * @extends Factory<MediaAssistantLog>
 */
class MediaAssistantLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'text' => fake()->sentence(),
        ];
    }
}
