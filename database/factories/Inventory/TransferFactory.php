<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;

/**
 * A draft between two new cities with no items. `holding()` puts assets on
 * it (waiting, not received); `inTransit()`, `received()` and `cancelled()`
 * set the status and the facts that go with it. Unlike the Actions the
 * factory moves no asset: it only builds the rows.
 *
 * @extends Factory<Transfer>
 */
class TransferFactory extends Factory
{
    protected $model = Transfer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => 'TR-9'.fake()->unique()->numberBetween(100, 999).'-'.fake()->unique()->numberBetween(1000, 9999),
            'from_city_id' => City::factory(),
            'to_city_id' => City::factory(),
            'status' => TransferStatus::Draft,
            'created_by' => User::factory(),
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => TransferStatus::Draft, 'sent_by' => null, 'sent_at' => null, 'received_by' => null, 'received_at' => null]);
    }

    /**
     * Sent three days ago.
     */
    public function inTransit(): static
    {
        return $this->state([
            'status' => TransferStatus::InTransit,
            'sent_by' => User::factory(),
            'sent_at' => now()->subDays(3),
        ]);
    }

    /**
     * Sent three days ago, received a day after it was sent (a `sent_at`
     * passed in moves `received_at` with it).
     */
    public function received(): static
    {
        return $this->state([
            'status' => TransferStatus::Received,
            'sent_by' => User::factory(),
            'sent_at' => now()->subDays(3),
            'received_by' => User::factory(),
            'received_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['sent_at'])->addDay(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => TransferStatus::Cancelled]);
    }

    /**
     * With these assets on it, none received yet.
     *
     * @param  iterable<Asset>  $assets
     */
    public function holding(iterable $assets): static
    {
        return $this->afterCreating(function (Transfer $transfer) use ($assets): void {
            foreach ($assets as $asset) {
                TransferItemFactory::new()->create(['transfer_id' => $transfer->id, 'asset_id' => $asset->id]);
            }
        });
    }
}
