<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;

/**
 * @extends Factory<MediaRequestComment>
 */
class MediaRequestCommentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'media_request_id' => MediaRequest::factory(),
            'employee_id' => EmployeeFactory::new(),
            'body' => fake()->sentence(),
        ];
    }
}
