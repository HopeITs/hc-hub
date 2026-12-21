<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Inventory\Models\SimPlan;

/**
 * A plan of Syriatel. `is_active` carries a database default, so the
 * definition leaves it to the database (.ai/rules/seeders.md); use
 * `inactive()` for a retired plan.
 *
 * @extends Factory<SimPlan>
 */
class SimPlanFactory extends Factory
{
    protected $model = SimPlan::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'operator' => 'syriatel',
            'name' => 'Plan '.fake()->unique()->numberBetween(1, 99999),
        ];
    }

    /**
     * A plan of MTN.
     */
    public function mtn(): static
    {
        return $this->state(['operator' => 'mtn']);
    }

    /**
     * A retired plan: lines on it keep it, no new line may take it.
     */
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
