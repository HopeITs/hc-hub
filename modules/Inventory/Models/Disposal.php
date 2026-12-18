<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Models\Media;
use App\Notifications\TracksActivity;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\DisposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Support\AssetAccess;

/**
 * A request to take an asset out of the register: sold, scrapped or written
 * off as lost (contracts §2, §3, §6.6). Written only by RequestDisposal and
 * DecideDisposal. Requesting changes nothing on the asset; an approval retires
 * it. Once decided the row is immutable and no row is ever deleted.
 *
 * `pending_marker` is PENDING while the request waits and null afterwards; the
 * unique (asset_id, pending_marker) index is the last guard against a second
 * pending request. The price and its currency are hidden and kept out of the
 * activity log by name; pages read them through priceFor(). The buyer is an
 * HR employee (id only, people are never copied) or a free-text name.
 *
 * Activity is logged under the morph key `inventory_disposal`: `requested`
 * (notifies the approvers of the asset's city) and `decided` (notifies the
 * requester). Both carry `requested_by` and `city_id` for the recipients.
 *
 * @property int $id
 * @property int $asset_id
 * @property DisposalType $type
 * @property DisposalStatus $status
 * @property string $reason
 * @property string|null $price
 * @property string|null $currency
 * @property int|null $buyer_employee_id
 * @property string|null $buyer_name
 * @property int $requested_by
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property int|null $pending_marker
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'asset_id', 'type', 'status', 'reason', 'price', 'currency', 'buyer_employee_id', 'buyer_name',
    'requested_by', 'decided_by', 'decided_at', 'decision_note', 'pending_marker',
])]
#[Hidden(['price', 'currency'])]
#[UseFactory(DisposalFactory::class)]
class Disposal extends Model implements TracksActivity
{
    /** @use HasFactory<DisposalFactory> */
    use HasFactory;

    use RecordsActivity;

    /**
     * The `pending_marker` of a request waiting for a decision.
     */
    public const int PENDING = 1;

    /**
     * The statuses an asset may leave the register from (§6.3): checked when
     * the request is made and again when it is approved.
     *
     * @var list<AssetStatus>
     */
    public const array REQUESTABLE_STATUSES = [AssetStatus::InStock, AssetStatus::Broken, AssetStatus::Missing];

    protected $table = 'inventory_disposals';

    /**
     * Mirror the nullable columns so a disposal that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'price' => null,
        'currency' => null,
        'buyer_employee_id' => null,
        'buyer_name' => null,
        'decided_by' => null,
        'decided_at' => null,
        'decision_note' => null,
        'pending_marker' => null,
    ];

    /**
     * A decided request is immutable and no request is deleted (§6.6).
     */
    protected static function booted(): void
    {
        static::updating(function (self $disposal): void {
            if ($disposal->getRawOriginal('status') !== DisposalStatus::Pending->value) {
                throw InvalidAssetState::disposalDecided();
            }
        });

        static::deleting(function (): never {
            throw InvalidAssetState::disposalNotDeletable();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'asset_id' => 'integer',
            'buyer_employee_id' => 'integer',
            'requested_by' => 'integer',
            'decided_by' => 'integer',
            'pending_marker' => 'integer',
            'type' => DisposalType::class,
            'status' => DisposalStatus::class,
            'price' => 'decimal:2',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === DisposalStatus::Pending;
    }

    /**
     * The price and its currency, for a user who may see them
     * (DisposalPolicy::viewPrice); null for anyone else. The one way pages
     * read the price.
     *
     * @return array{amount: string, currency: string|null}|null
     */
    public function priceFor(User $user): ?array
    {
        if ($this->price === null || ! $user->can('viewPrice', $this)) {
            return null;
        }

        return ['amount' => $this->price, 'currency' => $this->currency];
    }

    /**
     * The city of the asset, which decides who may act on the request.
     */
    public function cityId(): ?int
    {
        if ($this->relationLoaded('asset') && $this->asset !== null) {
            return $this->asset->city_id;
        }

        $cityId = Asset::query()->withTrashed()->whereKey($this->asset_id)->value('city_id');

        return $cityId === null ? null : (int) $cityId;
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * The buyer of a sale, when they are an employee.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function buyerEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'buyer_employee_id');
    }

    /**
     * Supporting documents (sale receipt, committee minutes), oldest first.
     *
     * @return MorphMany<Media, $this>
     */
    public function files(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->oldest('id');
    }

    /**
     * The requests $user may see: those of assets in the cities where they
     * hold `inventory.dispose` or `inventory.approve-disposal` (AssetAccess);
     * every city for a holder with `inventory.view-all`. Only where-clauses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $access = app(AssetAccess::class);
        $dispose = $access->cityIds($user, 'inventory.dispose');
        $approve = $access->cityIds($user, 'inventory.approve-disposal');

        if ($dispose === null || $approve === null) {
            return;
        }

        $cityIds = array_values(array_unique([...$dispose, ...$approve]));

        if ($cityIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($query->qualifyColumn('asset_id'), Asset::query()->withTrashed()->select('id')->whereIn('city_id', $cityIds));
    }

    public function activityModule(): string
    {
        return 'inventory';
    }

    public function activityProgramId(): ?int
    {
        $programId = Asset::query()->withTrashed()->whereKey($this->activityAttribute('asset_id'))->value('program_id');

        return $programId === null ? null : (int) $programId;
    }

    /**
     * The tag of the asset the request is about.
     */
    public function activityLabel(): string
    {
        return (string) Asset::query()->withTrashed()->whereKey($this->activityAttribute('asset_id'))->value('asset_tag');
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return ['status' => 'decided'];
    }

    protected function activityCreatedEvent(): string
    {
        return 'inventory_disposal.requested';
    }

    /**
     * The request and the decision notify; every other entry is only logged.
     * `requested_by` and `city_id` let InventoryRecipients find the people.
     * The amount is never logged: only whether the request has a price.
     *
     * @return array<string, mixed>
     */
    protected function activityProperties(string $event): array
    {
        $properties = [
            'disposal_id' => $this->getKey(),
            'type' => $this->type->value,
            'requested_by' => (int) $this->requested_by,
            'city_id' => $this->cityId(),
            'has_price' => $this->price !== null,
        ];

        if ($event === 'inventory_disposal.decided') {
            $names = fn (string $locale): string => (string) __('enums.inventory.disposal_status.'.$this->status->value, [], $locale);
            $properties['names'] = ['status' => [
                ['en' => (string) __('enums.inventory.disposal_status.pending', [], 'en'), 'ar' => (string) __('enums.inventory.disposal_status.pending', [], 'ar')],
                ['en' => $names('en'), 'ar' => $names('ar')],
            ]];
        }

        return $properties;
    }

    /**
     * The price is logged by name only; its value never reaches the log.
     *
     * @return list<string>
     */
    protected function activityRedactedFields(): array
    {
        return ['price', 'currency'];
    }
}
