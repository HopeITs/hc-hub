<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Inventory\Models\TransferItem;

/**
 * A waiting item of a new draft, for a new asset. `received()` confirms it
 * a day after `created_at` passed in (or now).
 *
 * @extends Factory<TransferItem>
 */
class TransferItemFactory extends Factory
{
    protected $model = TransferItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transfer_id' => TransferFactory::new(),
            'asset_id' => AssetFactory::new(),
        ];
    }

    public function received(): static
    {
        return $this->state([
            'received_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['created_at'] ?? now())->addDay(),
            'received_by' => User::factory(),
        ]);
    }
}
