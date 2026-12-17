<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Models\SimLine;

/**
 * An active Syriatel line (invented number 0933 + six digits) in a new city,
 * held by nobody. `mtn()` swaps the operator and the number's prefix
 * together, so the pair agrees as SimNumber says it should (give both when overriding).
 *
 * @extends Factory<SimLine>
 */
class SimLineFactory extends Factory
{
    protected $model = SimLine::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => '0933'.str_pad((string) fake()->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
            'operator' => 'syriatel',
            'status' => SimStatus::Active,
            'city_id' => City::factory(),
        ];
    }

    /**
     * An MTN line: operator and number prefix change together.
     */
    public function mtn(): static
    {
        return $this->state([
            'operator' => 'mtn',
            'number' => '0944'.str_pad((string) fake()->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
        ]);
    }

    /**
     * Registered in $city (a center given to create() must be in it).
     */
    public function forCity(City $city): static
    {
        return $this->state(['city_id' => $city->id]);
    }

    /**
     * A line with no city, visible only to a user scoped to every city.
     */
    public function withoutCity(): static
    {
        return $this->state(['city_id' => null]);
    }

    /**
     * Held by an employee (a new one unless given).
     */
    public function heldBy(?Employee $employee = null): static
    {
        return $this->state([
            'employee_id' => $employee === null ? Employee::factory() : $employee->id,
            'holder_label' => null,
        ]);
    }

    /**
     * A shared or office line held under a free-text label.
     */
    public function labelled(string $label): static
    {
        return $this->state(['employee_id' => null, 'holder_label' => $label]);
    }

    public function status(SimStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
