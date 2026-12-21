<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Notifications\TracksActivity;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\SimPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mobile plan of one operator (contracts §2, I15). `data`, `sms` and
 * `minutes` are the plan's own wording ("1.5 GB", "Unlimited"). A plan is
 * retired with `is_active = false`; lines already on it keep it. Written only
 * by SaveSimPlan.
 *
 * @property int $id
 * @property string $operator
 * @property string $name
 * @property string|null $price
 * @property string|null $data
 * @property string|null $sms
 * @property string|null $minutes
 * @property bool $is_active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['operator', 'name', 'price', 'data', 'sms', 'minutes', 'is_active'])]
#[UseFactory(SimPlanFactory::class)]
class SimPlan extends Model implements TracksActivity
{
    /** @use HasFactory<SimPlanFactory> */
    use HasFactory;

    use RecordsActivity;

    protected $table = 'inventory_sim_plans';

    /**
     * Mirror the nullable columns and the database default so a plan that has
     * not been round-tripped through the database still reports them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'price' => null,
        'data' => null,
        'sms' => null,
        'minutes' => null,
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<SimLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SimLine::class, 'plan_id');
    }

    public function activityModule(): string
    {
        return 'inventory';
    }

    public function activityProgramId(): ?int
    {
        return null;
    }

    public function activityLabel(): string
    {
        return (string) $this->activityAttribute('name');
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return [];
    }

    /**
     * A plan is catalogue data: logged, never notified.
     */
    protected function activityNotifies(): bool
    {
        return false;
    }
}
