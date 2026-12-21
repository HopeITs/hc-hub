<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Models\Activity;
use App\Models\Media;
use App\Notifications\ActivityRecorder;
use App\Notifications\EmployeeRecipients;
use App\Notifications\TracksActivity;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\AssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Support\AssetAccess;

/**
 * One device or piece of equipment in the register (contracts §2, §3).
 *
 * `status`, the holder columns, `city_id` and `center_id` are written only by
 * the Actions of contracts §5; `asset_tag` never changes (§6.7). The holder
 * columns mirror the open custody (§6.2), so "held by an employee" reads
 * `holder_type = employee` and `employee_id`. The purchase price is hidden
 * and redacted in the activity log; pages read it through purchasePriceFor().
 *
 * @property int $id
 * @property string $asset_tag
 * @property int $category_id
 * @property string|null $brand
 * @property string|null $model
 * @property string|null $serial_number
 * @property AssetStatus $status
 * @property AssetCondition $condition
 * @property int $city_id
 * @property int|null $center_id
 * @property int|null $program_id
 * @property HolderType $holder_type
 * @property int|null $employee_id
 * @property int|null $department_id
 * @property string|null $holder_label
 * @property array<string, mixed>|null $specs
 * @property CarbonImmutable|null $purchased_at
 * @property CarbonImmutable|null $entered_at
 * @property string|null $invoice_number
 * @property string|null $purchase_price
 * @property string|null $currency
 * @property string|null $notes
 * @property CarbonImmutable|null $last_verified_at
 * @property int|null $last_verified_by
 * @property string|null $legacy_source
 * @property int|null $legacy_row
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
#[Fillable([
    'asset_tag', 'category_id', 'brand', 'model', 'serial_number', 'status', 'condition',
    'city_id', 'center_id', 'program_id', 'holder_type', 'employee_id', 'department_id', 'holder_label',
    'specs', 'purchased_at', 'entered_at', 'invoice_number', 'purchase_price', 'currency', 'notes',
    'last_verified_at', 'last_verified_by', 'legacy_source', 'legacy_row',
])]
#[Hidden(['purchase_price', 'currency'])]
#[UseFactory(AssetFactory::class)]
class Asset extends Model implements TracksActivity
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory;

    use RecordsActivity {
        recordLifecycleActivity as recordStandardLifecycleActivity;
    }
    use SoftDeletes;

    /**
     * The currencies a purchase price may be recorded in.
     *
     * @var list<string>
     */
    public const array CURRENCIES = ['USD', 'SYP', 'EUR'];

    /**
     * The changed fields the activity log names in both languages, by the
     * kind of value they hold: an enum's label, or a record's name.
     *
     * @var array<string, string>
     */
    private const array ActivityNamedFields = [
        'status' => 'asset_status',
        'condition' => 'asset_condition',
        'holder_type' => 'holder_type',
        'category_id' => 'category',
        'program_id' => 'program',
        'city_id' => 'city',
        'center_id' => 'center',
        'department_id' => 'department',
    ];

    protected $table = 'inventory_assets';

    /**
     * The activity the next save is logged as (saveAsActivity()), instead
     * of the automatic `updated` / `status_changed` entry.
     *
     * @var array{event: string, properties: array<string, mixed>, notify: bool}|null
     */
    private ?array $namedActivity = null;

    /**
     * Mirror the nullable columns so an asset that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'brand' => null,
        'model' => null,
        'serial_number' => null,
        'center_id' => null,
        'program_id' => null,
        'employee_id' => null,
        'department_id' => null,
        'holder_label' => null,
        'specs' => null,
        'purchased_at' => null,
        'entered_at' => null,
        'invoice_number' => null,
        'purchase_price' => null,
        'currency' => null,
        'notes' => null,
        'last_verified_at' => null,
        'last_verified_by' => null,
        'legacy_source' => null,
        'legacy_row' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'city_id' => 'integer',
            'center_id' => 'integer',
            'program_id' => 'integer',
            'employee_id' => 'integer',
            'department_id' => 'integer',
            'last_verified_by' => 'integer',
            'status' => AssetStatus::class,
            'condition' => AssetCondition::class,
            'holder_type' => HolderType::class,
            'specs' => 'array',
            'purchased_at' => 'immutable_date',
            'entered_at' => 'immutable_date',
            'last_verified_at' => 'immutable_datetime',
            'purchase_price' => 'decimal:2',
            'legacy_row' => 'integer',
        ];
    }

    /**
     * Stored trimmed and upper-cased; an empty serial number is no serial.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function serialNumber(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => self::normalizeSerial($value));
    }

    /**
     * The form a serial number is stored and compared in.
     */
    public static function normalizeSerial(?string $value): ?string
    {
        $value = mb_strtoupper(trim((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * Refuse a serial number another asset (trashed ones included) already
     * has, naming that asset. Pass the normalized serial.
     *
     * @throws InvalidAssetState
     */
    public static function ensureSerialIsFree(?string $serial, ?int $ignoreAssetId = null): void
    {
        if ($serial === null) {
            return;
        }

        $existing = static::withTrashed()
            ->where('serial_number', $serial)
            ->when($ignoreAssetId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreAssetId))
            ->first(['id', 'asset_tag']);

        if ($existing !== null) {
            $actor = Auth::user();

            // The tag (and the link to the asset) go only to someone who may see that asset.
            if (! $actor instanceof User || ! static::query()->visibleTo($actor)->whereKey($existing->id)->exists()) {
                throw InvalidAssetState::duplicateSerialHidden();
            }

            throw InvalidAssetState::duplicateSerial($existing->id, $existing->asset_tag);
        }
    }

    /**
     * The purchase price and its currency, for a user who may update this
     * asset (`inventory.manage` in its city); null for anyone else. The one
     * way pages read the price.
     *
     * @return array{amount: string, currency: string|null}|null
     */
    public function purchasePriceFor(User $user): ?array
    {
        if ($this->purchase_price === null || ! $user->can('update', $this)) {
            return null;
        }

        return ['amount' => $this->purchase_price, 'currency' => $this->currency];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The holding employee while `holder_type` is employee.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The holding department while `holder_type` is department.
     *
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Photos and documents (the invoice) stored for this asset, oldest first.
     *
     * @return MorphMany<Media, $this>
     */
    public function files(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->oldest('id');
    }

    /**
     * Every hand-over of this asset, open or returned.
     *
     * @return HasMany<Custody, $this>
     */
    public function custodies(): HasMany
    {
        return $this->hasMany(Custody::class);
    }

    /**
     * Every request to take this asset out of the register, newest first.
     *
     * @return HasMany<Disposal, $this>
     */
    public function disposals(): HasMany
    {
        return $this->hasMany(Disposal::class)->latest('id');
    }

    /**
     * The custody not yet returned, if any (at most one, contracts §6.1).
     *
     * @return HasOne<Custody, $this>
     */
    public function openCustody(): HasOne
    {
        return $this->hasOne(Custody::class)->whereNull('returned_at');
    }

    /**
     * Every line this asset has had on a transfer, waiting or received.
     *
     * @return HasMany<TransferItem, $this>
     */
    public function transferItems(): HasMany
    {
        return $this->hasMany(TransferItem::class);
    }

    /**
     * The item not yet received on a transfer that is in transit (at most
     * one): the line behind the "in transit to …" badge. Eager-loadable.
     *
     * @return HasOne<TransferItem, $this>
     */
    public function inTransitItem(): HasOne
    {
        return $this->hasOne(TransferItem::class)
            ->whereNull('inventory_transfer_items.received_at')
            ->whereIn('inventory_transfer_items.transfer_id', fn ($query) => $query
                ->select('id')->from('inventory_transfers')->where('status', TransferStatus::InTransit->value));
    }

    /**
     * The audit lists this asset is on (contracts §2, I14).
     *
     * @return HasMany<AuditItem, $this>
     */
    public function auditItems(): HasMany
    {
        return $this->hasMany(AuditItem::class);
    }

    /**
     * Whether the asset is on a transfer that is in transit (contracts §6.4),
     * the one definition AssignAsset and ReturnAsset refuse on: an item not
     * yet received on an in-transit transfer. A draft does not count.
     */
    public function isInTransit(): bool
    {
        return $this->inTransitItem()->exists();
    }

    /**
     * Whether the asset is on a transfer that is still open: a draft, or in
     * transit with the item not yet received. For I13 (disposal) and I14
     * (audit), which must not act on an asset that is about to move.
     */
    public function isOnOpenTransfer(): bool
    {
        return static::query()->onOpenTransfer()->whereKey($this->getKey())->exists();
    }

    /**
     * The assets on an open transfer (a draft, or in transit and not yet received).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onOpenTransfer(Builder $query): void
    {
        $query->whereExists(fn ($items) => $items
            ->select(DB::raw(1))
            ->from('inventory_transfer_items')
            ->whereColumn('inventory_transfer_items.asset_id', $query->qualifyColumn('id'))
            ->whereNull('inventory_transfer_items.received_at')
            ->whereIn('inventory_transfer_items.transfer_id', fn ($transfers) => $transfers
                ->select('id')->from('inventory_transfers')
                ->whereIn('status', [TransferStatus::Draft->value, TransferStatus::InTransit->value])));
    }

    /**
     * Save the pending changes and log them as ONE activity named $event,
     * in place of the automatic `updated` / `status_changed` entry: the
     * changed values and their names are kept as the automatic entry keeps
     * them, `field` is `status` when the status changed, and $properties are
     * added. When nothing changed on the asset the entry is still written,
     * without changes. Only an entry with $notify fans out (after commit).
     *
     * @param  array<string, mixed>  $properties
     */
    public function saveAsActivity(string $event, array $properties = [], bool $notify = false): void
    {
        $updates = $this->exists && $this->isDirty();
        $this->namedActivity = ['event' => $event, 'properties' => $properties, 'notify' => $notify];

        try {
            $this->save();

            if (! $updates) {
                app(ActivityRecorder::class)->record($this, $event, [], $properties, $notify);
            }
        } finally {
            $this->namedActivity = null;
        }
    }

    /**
     * The update of a saveAsActivity() call is logged under its own name
     * while the original values are still known; every other event is
     * recorded as usual.
     */
    protected function recordLifecycleActivity(string $hook): void
    {
        if ($hook !== 'updated' || $this->namedActivity === null) {
            $this->recordStandardLifecycleActivity($hook);

            return;
        }

        if (! Activity::isRecording()) {
            return;
        }

        $event = $this->namedActivity['event'];
        $changes = $this->activityChanges();

        app(ActivityRecorder::class)->record($this, $event, $changes, [
            'field' => array_key_exists('status', $changes) ? 'status' : null,
            ...$this->activityProperties($event),
            ...$this->namedActivity['properties'],
        ], $this->namedActivity['notify']);
    }

    /**
     * The user who last confirmed the asset is where the register says.
     *
     * @return BelongsTo<User, $this>
     */
    public function lastVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_verified_by');
    }

    /**
     * The assets $user may see (contracts §3): every asset with
     * `inventory.view-all`; otherwise those in the cities where they hold
     * `inventory.view-city` (AssetAccess), plus, with `inventory.view-own`,
     * those their employee holds; nothing without either. Only where-clauses:
     * the query count does not grow with the rows.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->can('inventory.view-all')) {
            return;
        }

        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.view-city') ?? [];
        $employeeId = $user->can('inventory.view-own') ? $user->employee_id : null;

        if ($cityIds === [] && $employeeId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $query) use ($cityIds, $employeeId): void {
            if ($cityIds !== []) {
                $query->whereIn($query->qualifyColumn('city_id'), $cityIds);
            }

            if ($employeeId !== null) {
                $query->orWhere(fn (Builder $query) => $query->heldBy($employeeId));
            }
        });
    }

    /**
     * Assets whose tag, serial number, brand or model contain $term.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        if (trim($term) === '') {
            return;
        }

        $pattern = Like::contains($term);

        $query->where(fn (Builder $query) => $query
            ->whereLike($query->qualifyColumn('asset_tag'), $pattern)
            ->orWhereLike($query->qualifyColumn('serial_number'), $pattern)
            ->orWhereLike($query->qualifyColumn('brand'), $pattern)
            ->orWhereLike($query->qualifyColumn('model'), $pattern));
    }

    /**
     * Assets an employee holds now (the holder columns mirror the open custody).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function heldBy(Builder $query, Employee|int $employee): void
    {
        $query->where($query->qualifyColumn('holder_type'), HolderType::Employee->value)
            ->where($query->qualifyColumn('employee_id'), $employee instanceof Employee ? $employee->id : $employee);
    }

    public function activityModule(): string
    {
        return 'inventory';
    }

    public function activityProgramId(): ?int
    {
        $programId = $this->activityAttribute('program_id');

        return $programId === null ? null : (int) $programId;
    }

    public function activityLabel(): string
    {
        return (string) $this->activityAttribute('asset_tag');
    }

    /**
     * @return list<string>
     */
    public function activityEmployeeFields(): array
    {
        return ['employee_id'];
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return ['status' => 'status_changed'];
    }

    /**
     * The changed enum and foreign-key fields by name in both languages, so
     * the timeline reads "Poor" or a city's name instead of a key or an id
     * in either interface language. The recorder spreads these properties
     * after the employee names it adds itself, so a `names` key here would
     * replace them: the employee names are added here too.
     *
     * @return array<string, mixed>
     */
    protected function activityProperties(string $event): array
    {
        $changes = $this->getChanges();
        $names = [];

        foreach (self::ActivityNamedFields as $field => $kind) {
            if (array_key_exists($field, $changes)) {
                $names[$field] = [
                    $this->activityNameOf($kind, $this->getRawOriginal($field)),
                    $this->activityNameOf($kind, $this->getAttributes()[$field] ?? null),
                ];
            }
        }

        $employeeFields = array_values(array_intersect($this->activityEmployeeFields(), array_keys($changes)));

        if ($employeeFields !== []) {
            $ids = [];

            foreach ($employeeFields as $field) {
                $ids[] = (int) $this->getRawOriginal($field);
                $ids[] = (int) ($this->getAttributes()[$field] ?? 0);
            }

            $employees = app(EmployeeRecipients::class)->names($ids);

            foreach ($employeeFields as $field) {
                $names[$field] = [
                    $employees[(int) $this->getRawOriginal($field)] ?? null,
                    $employees[(int) ($this->getAttributes()[$field] ?? 0)] ?? null,
                ];
            }
        }

        return $names === [] ? [] : ['names' => $names];
    }

    /**
     * One side of a change in both languages: an enum label, or a record's
     * name; null when there is no value or the record is gone.
     *
     * @return array{en: string, ar: string}|null
     */
    private function activityNameOf(string $kind, mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $enum = fn (string $value): array => [
            'en' => (string) __('enums.inventory.'.$kind.'.'.$value, [], 'en'),
            'ar' => (string) __('enums.inventory.'.$kind.'.'.$value, [], 'ar'),
        ];

        if (in_array($kind, ['asset_status', 'asset_condition', 'holder_type'], true)) {
            return $enum((string) $value);
        }

        $id = (int) $value;

        if (in_array($kind, ['department', 'program'], true)) {
            $name = $kind === 'department' ? Department::nameOf($id) : Program::nameOf($id);

            return $name === '' ? null : ['en' => $name, 'ar' => $name];
        }

        $record = match ($kind) {
            'category' => Category::query()->whereKey($id)->first(['name_en', 'name_ar']),
            'city' => City::query()->whereKey($id)->first(['name_en', 'name_ar']),
            default => Center::query()->whereKey($id)->first(['name_en', 'name_ar']),
        };

        return $record === null ? null : ['en' => (string) $record->name_en, 'ar' => (string) $record->name_ar];
    }

    /**
     * The automatic entries (created, updated, status_changed, deleted) are
     * only logged. The custody Actions name their own entries and decide
     * which one notifies (saveAsActivity(), contracts §8).
     */
    protected function activityNotifies(): bool
    {
        return false;
    }

    /**
     * The price is logged by name only; its value never reaches the log.
     *
     * @return list<string>
     */
    protected function activityRedactedFields(): array
    {
        return ['purchase_price', 'currency'];
    }
}
