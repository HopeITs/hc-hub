<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Notifications\ActivityRecorder;
use App\Notifications\TracksActivity;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\TransferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Support\AssetAccess;

/**
 * A shipment of assets from one city (or center) to another (contracts §2,
 * §5). Draft while IT lists what is sent, in transit once sent, received when
 * every item is confirmed or the destination closes it, cancelled when a
 * draft is abandoned. Written only by the Actions in `Actions\Transfers`;
 * they log the named entries below (`inventory_transfer.created`,
 * `.items_added`, `.item_removed`, `.sent`, `.item_received`, `.closed`,
 * `.cancelled`) through logActivity(), so the model's own lifecycle hooks
 * stay silent.
 *
 * @property int $id
 * @property string $reference
 * @property int $from_city_id
 * @property int|null $from_center_id
 * @property int $to_city_id
 * @property int|null $to_center_id
 * @property TransferStatus $status
 * @property int|null $sent_by
 * @property CarbonImmutable|null $sent_at
 * @property int|null $received_by
 * @property CarbonImmutable|null $received_at
 * @property int $created_by
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'reference', 'from_city_id', 'from_center_id', 'to_city_id', 'to_center_id', 'status',
    'sent_by', 'sent_at', 'received_by', 'received_at', 'created_by', 'notes',
])]
#[UseFactory(TransferFactory::class)]
class Transfer extends Model implements TracksActivity
{
    /** @use HasFactory<TransferFactory> */
    use HasFactory;

    use RecordsActivity;

    protected $table = 'inventory_transfers';

    /**
     * Mirror the nullable columns so a transfer that has not been
     * round-tripped through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'from_center_id' => null,
        'to_center_id' => null,
        'sent_by' => null,
        'sent_at' => null,
        'received_by' => null,
        'received_at' => null,
        'notes' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_city_id' => 'integer',
            'from_center_id' => 'integer',
            'to_city_id' => 'integer',
            'to_center_id' => 'integer',
            'sent_by' => 'integer',
            'received_by' => 'integer',
            'created_by' => 'integer',
            'status' => TransferStatus::class,
            'sent_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === TransferStatus::Draft;
    }

    public function isInTransit(): bool
    {
        return $this->status === TransferStatus::InTransit;
    }

    /**
     * @return HasMany<TransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(TransferItem::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function fromCity(): BelongsTo
    {
        return $this->belongsTo(City::class, 'from_city_id');
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function fromCenter(): BelongsTo
    {
        return $this->belongsTo(Center::class, 'from_center_id');
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function toCity(): BelongsTo
    {
        return $this->belongsTo(City::class, 'to_city_id');
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function toCenter(): BelongsTo
    {
        return $this->belongsTo(Center::class, 'to_center_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * The transfers $user may see: those that leave from or arrive in a city
     * where they hold `inventory.transfer` (AssetAccess: null is every city,
     * an empty list is none).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.transfer');

        if ($cityIds === null) {
            return;
        }

        if ($cityIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $query) => $query
            ->whereIn($query->qualifyColumn('from_city_id'), $cityIds)
            ->orWhereIn($query->qualifyColumn('to_city_id'), $cityIds));
    }

    /**
     * Log one named entry on this transfer, with both places by name in en
     * and ar. Only an entry with $notify fans out (after commit).
     *
     * @param  array<string, mixed>  $properties
     */
    public function logActivity(string $event, array $properties = [], bool $notify = false): void
    {
        $this->loadMissing(['fromCity', 'toCity', 'fromCenter', 'toCenter']);

        $name = fn (City|Center|null $place): ?array => $place === null ? null : ['en' => (string) $place->name_en, 'ar' => (string) $place->name_ar];

        app(ActivityRecorder::class)->record($this, $event, [], [
            'from_city_id' => $this->from_city_id,
            'to_city_id' => $this->to_city_id,
            'from_city' => $name($this->fromCity),
            'to_city' => $name($this->toCity),
            'from_center' => $name($this->fromCenter),
            'to_center' => $name($this->toCenter),
            ...$properties,
        ], $notify);
    }

    /**
     * The Actions log their own named entries; no lifecycle hook records one.
     */
    protected function recordLifecycleActivity(string $hook): void {}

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
        return (string) $this->activityAttribute('reference');
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return [];
    }

    protected function activityNotifies(): bool
    {
        return false;
    }
}
