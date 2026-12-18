<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Notifications\TracksActivity;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\AuditFactory;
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
use Modules\Inventory\Support\AssetAccess;

/**
 * A stock-take of a city, or of one center of it (contracts §2, I14): open
 * until `closed_at` is set. Written only by the Actions of Audits\*; a closed
 * audit is immutable. It logs `inventory_audit.started` and `.closed` (the
 * Actions record them), never the automatic created / updated entries.
 *
 * @property int $id
 * @property int $city_id
 * @property int|null $center_id
 * @property int $started_by
 * @property CarbonImmutable $started_at
 * @property int|null $closed_by
 * @property CarbonImmutable|null $closed_at
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['city_id', 'center_id', 'started_by', 'started_at', 'closed_by', 'closed_at', 'notes'])]
#[UseFactory(AuditFactory::class)]
class Audit extends Model implements TracksActivity
{
    /** @use HasFactory<AuditFactory> */
    use HasFactory;

    use RecordsActivity;

    protected $table = 'inventory_audits';

    /**
     * What CloseAudit did to the assets of the audit it just closed
     * (not stored): `marked_missing` items nobody recorded, `applied` assets
     * written (Missing / Broken), `verified` assets confirmed, `skipped`
     * assets whose status no longer allowed the change (or that were
     * deleted meanwhile). Empty on an audit that was not closed by this call.
     *
     * @var array{marked_missing: int, applied: int, verified: int, skipped: int}|array{}
     */
    public array $closeOutcome = [];

    /**
     * Mirror the nullable columns so an audit that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'center_id' => null,
        'closed_by' => null,
        'closed_at' => null,
        'notes' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'city_id' => 'integer',
            'center_id' => 'integer',
            'started_by' => 'integer',
            'closed_by' => 'integer',
            'started_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether results can still be recorded.
     */
    public function isOpen(): bool
    {
        return $this->closed_at === null;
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
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<AuditItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AuditItem::class);
    }

    /**
     * Audits not closed yet.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('closed_at'));
    }

    /**
     * The audits $user may see: those of the cities where they hold
     * `inventory.audit` (AssetAccess; every city when that is null, none
     * when it is empty). Only where-clauses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.audit');

        if ($cityIds === null) {
            return;
        }

        if ($cityIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($query->qualifyColumn('city_id'), $cityIds);
    }

    public function activityModule(): string
    {
        return 'inventory';
    }

    public function activityProgramId(): ?int
    {
        return null;
    }

    /**
     * The center audited, or the city when the whole city is.
     */
    public function activityLabel(): string
    {
        $centerId = $this->activityAttribute('center_id');

        if ($centerId !== null) {
            return (string) Center::query()->whereKey((int) $centerId)->first()?->name;
        }

        return City::nameOf((int) $this->activityAttribute('city_id'));
    }

    /**
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return [];
    }

    /**
     * The Actions log `started` and `closed` themselves, after the rows are
     * written: the automatic created / updated entries would only repeat them.
     */
    protected function recordLifecycleActivity(string $hook): void {}

    /**
     * An audit is logged, never notified (no notifications in v1).
     */
    protected function activityNotifies(): bool
    {
        return false;
    }
}
