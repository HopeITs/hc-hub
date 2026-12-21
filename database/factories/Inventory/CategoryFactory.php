<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Models\Category;

/**
 * `requires_serial`, `has_specs`, `is_active` and `sort` carry database
 * defaults, so the definition leaves them to the database
 * (.ai/rules/seeders.md); use `inactive()` for a switched-off category.
 *
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
{
    protected $model = Category::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'name_en' => 'Category '.$number,
            'name_ar' => 'فئة '.$number,
            'slug' => 'category-'.$number,
            'group' => CategoryGroup::Other,
        ];
    }

    /**
     * A category taken off new selection.
     */
    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
