<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Models\MediaAssistantLesson;

/**
 * @extends Factory<MediaAssistantLesson>
 */
class MediaAssistantLessonFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'phrase' => fake()->unique()->words(2, true),
        ];
    }

    /**
     * A phrase that leads to a kind of media request.
     */
    public function forRequest(): static
    {
        return $this->state(['meaning' => 'request', 'service' => '001', 'type' => 'new', 'format' => 'poster']);
    }

    /**
     * A phrase answered with a plain reply.
     */
    public function reply(): static
    {
        return $this->state(['meaning' => 'reply', 'reply' => fake()->sentence()]);
    }
}
