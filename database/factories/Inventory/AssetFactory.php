<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;

/**
 * An asset in stock in a new city's IT store. The tag is a plain unique
 * string, not one from AssetTagGenerator: tests of the generator call it.
 * `inUse()` sets the holder columns as the open custody would (contracts
 * §6.2) but creates no custody row: a test that needs the open custody
 * builds it with CustodyFactory or hands the asset over through AssignAsset.
 *
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    protected $model = Asset::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_tag' => 'TST-GEN-'.fake()->unique()->numberBetween(1, 9_999_999),
            'category_id' => CategoryFactory::new(),
            'status' => AssetStatus::InStock,
            'condition' => AssetCondition::Good,
            'city_id' => City::factory(),
            'holder_type' => HolderType::Store,
        ];
    }

    /**
     * In the IT store of its city, held by nobody.
     */
    public function inStock(): static
    {
        return $this->state([
            'status' => AssetStatus::InStock,
            'holder_type' => HolderType::Store,
            'employee_id' => null,
            'department_id' => null,
        ]);
    }

    /**
     * Handed to an employee (a new one unless given).
     */
    public function inUse(?Employee $employee = null): static
    {
        return $this->state([
            'status' => AssetStatus::InUse,
            'holder_type' => HolderType::Employee,
            'employee_id' => $employee === null ? Employee::factory() : $employee->id,
            'department_id' => null,
        ]);
    }

    public function broken(): static
    {
        return $this->state(['status' => AssetStatus::Broken]);
    }

    public function missing(): static
    {
        return $this->state(['status' => AssetStatus::Missing]);
    }

    public function sold(): static
    {
        return $this->state(['status' => AssetStatus::Sold]);
    }

    /**
     * Registered in $city (a center given to create() must be in it).
     */
    public function forCity(City $city): static
    {
        return $this->state(['city_id' => $city->id]);
    }
}
