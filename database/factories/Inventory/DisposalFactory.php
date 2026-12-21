<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Models\Disposal;

/**
 * A pending request to scrap a new asset (a broken one, in the city of its
 * own). The states set the columns a decision sets; they change nothing on
 * the asset: a test that needs a retired asset builds it or runs DecideDisposal.
 * `sold()` carries a price, a currency and a buyer name.
 *
 * @extends Factory<Disposal>
 */
class DisposalFactory extends Factory
{
    protected $model = Disposal::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asset_id' => AssetFactory::new()->broken(),
            'type' => DisposalType::Disposed,
            'status' => DisposalStatus::Pending,
            'reason' => 'Beyond repair',
            'requested_by' => User::factory(),
            'pending_marker' => Disposal::PENDING,
        ];
    }

    public function pending(): static
    {
        return $this->state([
            'status' => DisposalStatus::Pending,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
            'pending_marker' => Disposal::PENDING,
        ]);
    }

    /**
     * Approved a day after the request.
     */
    public function approved(): static
    {
        return $this->state([
            'status' => DisposalStatus::Approved,
            'decided_by' => User::factory(),
            'decided_at' => now()->subHour(),
            'pending_marker' => null,
        ]);
    }

    public function rejected(): static
    {
        return $this->state([
            'status' => DisposalStatus::Rejected,
            'decided_by' => User::factory(),
            'decided_at' => now()->subHour(),
            'decision_note' => 'Still usable',
            'pending_marker' => null,
        ]);
    }

    /**
     * A sale to a named buyer.
     */
    public function sold(): static
    {
        return $this->state([
            'type' => DisposalType::Sold,
            'price' => '250.00',
            'currency' => 'USD',
            'buyer_name' => 'Sample Buyer',
        ]);
    }

    public function lost(): static
    {
        return $this->state(['type' => DisposalType::Lost]);
    }
}
