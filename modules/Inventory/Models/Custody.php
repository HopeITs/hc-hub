<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Carbon\CarbonImmutable;
use Database\Factories\Inventory\CustodyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Center;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\HolderType;

/**
 * One hand-over of an asset to an employee, a center or a department, open
 * until it is returned (contracts §2, §6.1). Written only by the custody
 * Actions (AssignAsset, AcknowledgeCustody, ReturnAsset); it records no
 * activity of its own: those Actions log one entry on the asset.
 *
 * `open_marker` is OPEN while `returned_at` is null and null afterwards; the
 * unique (asset_id, open_marker) index is the last guard against a second
 * open custody.
 *
 * @property int $id
 * @property int $asset_id
 * @property HolderType $holder_type
 * @property int|null $employee_id
 * @property int|null $center_id
 * @property int|null $department_id
 * @property int $handed_by
 * @property CarbonImmutable $handed_at
 * @property AssetCondition $condition_out
 * @property CarbonImmutable|null $acknowledged_at
 * @property int|null $acknowledged_by
 * @property CarbonImmutable|null $returned_at
 * @property int|null $received_by
 * @property AssetCondition|null $condition_in
 * @property string|null $notes
 * @property int|null $checklist_id
 * @property int|null $open_marker
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'asset_id', 'holder_type', 'employee_id', 'center_id', 'department_id',
    'handed_by', 'handed_at', 'condition_out', 'acknowledged_at', 'acknowledged_by',
    'returned_at', 'received_by', 'condition_in', 'notes', 'checklist_id', 'open_marker',
])]
#[UseFactory(CustodyFactory::class)]
class Custody extends Model
{
    /** @use HasFactory<CustodyFactory> */
    use HasFactory;

    /**
     * The `open_marker` of a custody that has not been returned.
     */
    public const int OPEN = 1;

    protected $table = 'inventory_custodies';

    /**
     * Mirror the nullable columns so a custody that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'employee_id' => null,
        'center_id' => null,
        'department_id' => null,
        'acknowledged_at' => null,
        'acknowledged_by' => null,
        'returned_at' => null,
        'received_by' => null,
        'condition_in' => null,
        'notes' => null,
        'checklist_id' => null,
        'open_marker' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            'employee_id' => 'integer',
            'center_id' => 'integer',
            'department_id' => 'integer',
            'handed_by' => 'integer',
            'acknowledged_by' => 'integer',
            'received_by' => 'integer',
            'checklist_id' => 'integer',
            'open_marker' => 'integer',
            'holder_type' => HolderType::class,
            'condition_out' => AssetCondition::class,
            'condition_in' => AssetCondition::class,
            'handed_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether the asset is still with this holder.
     */
    public function isOpen(): bool
    {
        return $this->returned_at === null;
    }

    /**
     * Whether the holder (or IT, for a center or department) confirmed receipt.
     */
    public function isAcknowledged(): bool
    {
        return $this->acknowledged_at !== null;
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * The holding employee of an employee custody.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The holding center of a center custody (the asset's own `center_id`
     * is where it is registered, not who holds it).
     *
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * The holding department of a department custody.
     *
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function handedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * Custodies not yet returned.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('returned_at'));
    }
}
