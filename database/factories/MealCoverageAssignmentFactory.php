<?php

namespace Database\Factories;

use Database\Factories\Concerns\CreatesHrRecords;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Tracking\Enums\MealCoverageScope;
use Modules\Tracking\Models\MealCoverageAssignment;
use Modules\Tracking\Support\Reporting\ReportPlace;

/**
 * @extends Factory<MealCoverageAssignment>
 */
class MealCoverageAssignmentFactory extends Factory
{
    use CreatesHrRecords;

    /**
     * Define the model's default state: a governorate officer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scope_type' => MealCoverageScope::City,
            'city_id' => fn (): int => $this->createHrCity(),
            'employee_id' => fn (): int => $this->createHrEmployee(),
        ];
    }

    /**
     * The officer of the given governorate (HR city).
     */
    public function forCity(?int $cityId = null): static
    {
        return $this->state(fn (): array => [
            'scope_type' => MealCoverageScope::City,
            'city_id' => $cityId ?? $this->createHrCity(),
        ]);
    }

    public function forPlace(ReportPlace $place): static
    {
        return $this->state([
            'scope_type' => MealCoverageScope::Place,
            'city_id' => $place->cityId,
            'program_id' => $place->programId,
            'center_id' => $place->centerId,
            'city_wide' => $place->cityWide,
            'scope_key' => 'place:'.$place->key(),
        ]);
    }
}
