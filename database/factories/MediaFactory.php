<?php

namespace Database\Factories;

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Media;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ProposalLocation;

/**
 * @extends Factory<Media>
 */
class MediaFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * `collection`, `disk` and `uploaded_at` are left to the column defaults so
     * the schema tests keep exercising them. The owner defaults to a location row
     * (a place of a proposal), the common case.
     *
     * `mediable_type` is set to the morph map KEY, not a class name, exactly as
     * the column stores it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $types = FileType::uploadTypes();
        $type = $types[array_rand($types)];
        $name = fake()->slug(3).'.'.$type->value;

        return [
            'mediable_type' => 'proposal_location',
            'mediable_id' => ProposalLocation::factory(),
            'path' => 'media/'.fake()->uuid().'.'.$type->value,
            'original_name' => $name,
            'mime_type' => $type->mimeType(),
            'size' => fake()->numberBetween(20_000, 8_000_000),
            'type' => $type,
            'uploaded_by' => User::factory(),
        ];
    }

    /**
     * Put this file in a named collection.
     */
    public function inCollection(MediaCollection $collection): static
    {
        return $this->state(['collection' => $collection]);
    }
}
