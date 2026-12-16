<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Enums\Locale;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\Inventory\Enums\CategoryGroup;

/**
 * A kind of item the organisation keeps, such as a laptop or a router
 * (contracts.md §2). The rows are written by InventoryCategorySeeder; no page
 * edits them yet.
 *
 * @property int $id
 * @property string $name_en
 * @property string $name_ar
 * @property-read string $name the name in the interface language
 * @property string $slug
 * @property CategoryGroup $group
 * @property bool $requires_serial
 * @property bool $has_specs
 * @property bool $is_active
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name_en', 'name_ar', 'slug', 'group', 'requires_serial', 'has_specs', 'is_active', 'sort'])]
#[UseFactory(CategoryFactory::class)]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $table = 'inventory_categories';

    /**
     * Mirror the column defaults so a category that has not been round-tripped
     * through the database still reports them under strict mode (the factory
     * leaves these columns to the database).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'requires_serial' => false,
        'has_specs' => false,
        'is_active' => true,
        'sort' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'group' => CategoryGroup::class,
            'requires_serial' => 'boolean',
            'has_specs' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * The name in the interface language (Arabic when it has one).
     *
     * @return Attribute<string, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => Locale::current() === Locale::Arabic && trim($this->name_ar) !== ''
            ? trim($this->name_ar)
            : trim($this->name_en));
    }
}
