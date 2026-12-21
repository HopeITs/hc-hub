<?php

declare(strict_types=1);

namespace Database\Factories\Inventory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;

/**
 * An unrecorded item of a new audit, for an asset created in the audit's
 * city. `found()`, `missing()` and `damaged()` record a result (checked by a
 * new user a minute after the audit started); `added()` is an asset found
 * off the list.
 *
 * @extends Factory<AuditItem>
 */
class AuditItemFactory extends Factory
{
    protected $model = AuditItem::class;

    /**
     * Define the model's default state. `audit_id` comes first so the
     * asset closure sees it resolved.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'audit_id' => AuditFactory::new(),
            'asset_id' => fn (array $attributes): int => AssetFactory::new()
                ->state(['city_id' => Audit::query()->whereKey($attributes['audit_id'])->value('city_id')])
                ->createOne()->id,
            'is_added' => false,
        ];
    }

    public function found(): static
    {
        return $this->recorded(AuditResult::Found);
    }

    public function missing(): static
    {
        return $this->recorded(AuditResult::Missing);
    }

    public function damaged(): static
    {
        return $this->recorded(AuditResult::Damaged);
    }

    /**
     * Found, but not on the list: added during the audit.
     */
    public function added(): static
    {
        return $this->recorded(AuditResult::Found)->state(['is_added' => true]);
    }

    private function recorded(AuditResult $result): static
    {
        return $this->state([
            'result' => $result,
            'checked_by' => User::factory(),
            'checked_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse(
                Audit::query()->whereKey($attributes['audit_id'])->value('started_at'),
            )->addMinute(),
        ]);
    }
}
