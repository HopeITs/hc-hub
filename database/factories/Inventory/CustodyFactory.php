<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Custody;

/**
 * An open custody of a new employee. Unless an asset is given, the asset is
 * created to match the custody (contracts §6.2): in use with the same holder
 * while it is open, in stock in the store once it is returned. A center or
 * department custody needs its `center_id` / `department_id` passed in.
 *
 * @extends Factory<Custody>
 */
class CustodyFactory extends Factory
{
    protected $model = Custody::class;

    /**
     * Define the model's default state. The holder and asset keys come
     * first so the asset closure sees them resolved.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'holder_type' => HolderType::Employee,
            'employee_id' => fn (array $attributes): ?Factory => self::holderTypeOf($attributes) === HolderType::Employee ? Employee::factory() : null,
            'center_id' => null,
            'department_id' => null,
            'handed_by' => User::factory(),
            'handed_at' => now()->subDays(3),
            'condition_out' => AssetCondition::Good,
            'open_marker' => Custody::OPEN,
            'asset_id' => fn (array $attributes): int => AssetFactory::new()->state(self::assetStateFor($attributes))->createOne()->id,
        ];
    }

    /**
     * Still with its holder.
     */
    public function open(): static
    {
        return $this->state([
            'returned_at' => null,
            'received_by' => null,
            'condition_in' => null,
            'open_marker' => Custody::OPEN,
        ]);
    }

    /**
     * Returned a day after the hand-over passed in.
     */
    public function returned(): static
    {
        return $this->state([
            'returned_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['handed_at'])->addDay(),
            'received_by' => User::factory(),
            'condition_in' => AssetCondition::Good,
            'open_marker' => null,
        ]);
    }

    /**
     * Receipt confirmed an hour after the hand-over passed in.
     */
    public function acknowledged(): static
    {
        return $this->state([
            'acknowledged_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['handed_at'])->addHour(),
            'acknowledged_by' => User::factory(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function holderTypeOf(array $attributes): HolderType
    {
        $type = $attributes['holder_type'];

        return $type instanceof HolderType ? $type : HolderType::from((string) $type);
    }

    /**
     * The asset columns that mirror this custody.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function assetStateFor(array $attributes): array
    {
        if ($attributes['open_marker'] === null) {
            return ['status' => AssetStatus::InStock, 'holder_type' => HolderType::Store, 'employee_id' => null, 'department_id' => null];
        }

        $type = self::holderTypeOf($attributes);

        return [
            'status' => AssetStatus::InUse,
            'holder_type' => $type,
            'employee_id' => $type === HolderType::Employee ? $attributes['employee_id'] : null,
            'department_id' => $type === HolderType::Department ? $attributes['department_id'] : null,
        ];
    }
}
