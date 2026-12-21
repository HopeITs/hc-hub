<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\License;

/**
 * A licence for an invented antivirus product with an invented key
 * (TEST-KEY-000001...), in a new city, held by nobody, with no expiry.
 * `is_needed` is left to the database default (true).
 *
 * @extends Factory<License>
 */
class LicenseFactory extends Factory
{
    protected $model = License::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product' => 'Testguard',
            'license_key' => 'TEST-KEY-'.str_pad((string) fake()->unique()->numberBetween(1, 999999), 6, '0', STR_PAD_LEFT),
            'city_id' => City::factory(),
        ];
    }

    /**
     * Registered in $city.
     */
    public function forCity(City $city): static
    {
        return $this->state(['city_id' => $city->id]);
    }

    /**
     * A licence with no city, visible only to a user scoped to every city.
     */
    public function withoutCity(): static
    {
        return $this->state(['city_id' => null]);
    }

    /**
     * Ended yesterday (or $days ago).
     */
    public function expired(int $days = 1): static
    {
        return $this->state(['expires_at' => now()->subDays($days)->toDateString()]);
    }

    /**
     * Ends $days from today.
     */
    public function expiringIn(int $days): static
    {
        return $this->state(['expires_at' => now()->addDays($days)->toDateString()]);
    }

    /**
     * Used by an employee (a new one unless given).
     */
    public function heldBy(?Employee $employee = null): static
    {
        return $this->state([
            'employee_id' => $employee === null ? Employee::factory() : $employee->id,
            'holder_label' => null,
        ]);
    }

    /**
     * Used by a shared or office label.
     */
    public function labelled(string $label): static
    {
        return $this->state(['employee_id' => null, 'holder_label' => $label]);
    }

    /**
     * Installed on a device (a new asset unless given).
     */
    public function onAsset(?Asset $asset = null): static
    {
        return $this->state(['asset_id' => $asset === null ? AssetFactory::new() : $asset->id]);
    }
}
