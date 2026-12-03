<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Models\MediaPackFile;

/**
 * @extends Factory<MediaPackFile>
 */
class MediaPackFileFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'path' => '001 Logos/'.fake()->unique()->lexify('??????').'.svg',
        ];
    }

    /**
     * A file taken out of the pack.
     */
    public function removed(): static
    {
        return $this->state(['removed' => true, 'stored' => null]);
    }
}
