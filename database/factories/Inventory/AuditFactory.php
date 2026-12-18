<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Audit;

/**
 * An open audit of a whole new city, started yesterday.
 *
 * @extends Factory<Audit>
 */
class AuditFactory extends Factory
{
    protected $model = Audit::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'city_id' => City::factory(),
            'center_id' => null,
            'started_by' => User::factory(),
            'started_at' => now()->subDay(),
        ];
    }

    /**
     * Not closed yet.
     */
    public function open(): static
    {
        return $this->state(['closed_by' => null, 'closed_at' => null]);
    }

    /**
     * Closed an hour after the start passed in.
     */
    public function closed(): static
    {
        return $this->state([
            'closed_by' => User::factory(),
            'closed_at' => fn (array $attributes) => CarbonImmutable::parse($attributes['started_at'])->addHour(),
        ]);
    }
}
