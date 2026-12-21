<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Notifications\EmployeeRecipients;
use App\Notifications\TracksActivity;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\LicenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Support\AssetAccess;

/**
 * One software licence of the organisation (contracts §2, I16). `license_key`
 * is the only secret the module stores: the built-in `encrypted` cast keeps it
 * encrypted at rest, `$hidden` keeps it out of arrays, JSON and the activity
 * log, and no list, export or search ever selects it (COLUMNS names the rest).
 * It is read only through RevealLicenseKey. The user is an employee or a
 * free-text label, never both; the device (`asset`) is independent of both.
 * A licence with no city is visible only to a user scoped to every city.
 * Written only by SaveLicense; a licence is never deleted.
 *
 * @property int $id
 * @property string $product
 * @property string|null $type
 * @property string $license_key
 * @property CarbonImmutable|null $expires_at
 * @property int|null $program_id
 * @property int|null $city_id
 * @property int|null $employee_id
 * @property int|null $asset_id
 * @property string|null $holder_label
 * @property bool $is_needed
 * @property string|null $notes
 * @property string|null $legacy_source
 * @property int|null $legacy_row
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'product', 'type', 'license_key', 'expires_at', 'program_id', 'city_id', 'employee_id', 'asset_id',
    'holder_label', 'is_needed', 'notes', 'legacy_source', 'legacy_row',
])]
#[UseFactory(LicenseFactory::class)]
class License extends Model implements TracksActivity
{
    /** @use HasFactory<LicenseFactory> */
    use HasFactory;

    use RecordsActivity;

    /**
     * Every column a list or an export may select: all but `license_key`.
     *
     * @var list<string>
     */
    public const array COLUMNS = [
        'id', 'product', 'type', 'expires_at', 'program_id', 'city_id', 'employee_id', 'asset_id',
        'holder_label', 'is_needed', 'notes', 'created_at', 'updated_at',
    ];

    /**
     * The changed foreign keys the activity log names in both languages.
     *
     * @var array<string, string>
     */
    private const array ActivityNamedFields = [
        'program_id' => 'program',
        'city_id' => 'city',
        'asset_id' => 'asset',
    ];

    protected $table = 'inventory_licenses';

    /**
     * @var list<string>
     */
    protected $hidden = ['license_key'];

    /**
     * Mirror the nullable columns so a licence that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => null,
        'expires_at' => null,
        'program_id' => null,
        'city_id' => null,
        'employee_id' => null,
        'asset_id' => null,
        'holder_label' => null,
        'is_needed' => true,
        'notes' => null,
        'legacy_source' => null,
        'legacy_row' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'license_key' => 'encrypted',
            'expires_at' => 'date',
            'program_id' => 'integer',
            'city_id' => 'integer',
            'employee_id' => 'integer',
            'asset_id' => 'integer',
            'is_needed' => 'boolean',
            'legacy_row' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * The employee who uses the licence, when it is not a labelled one.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The device the licence is installed on.
     *
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * The licences $user may see: those in the cities where they hold
     * `inventory.licenses.manage` (AssetAccess, as for SIM lines). A user
     * scoped to every city sees every licence, those with no city included;
     * anyone else never sees one with no city. Only where-clauses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.licenses.manage');

        if ($cityIds === null) {
            return;
        }

        if ($cityIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($query->qualifyColumn('city_id'), $cityIds);
    }

    /**
     * Licences whose product, type, holder label, notes or user's name contains
     * $term. The key is encrypted and never searched.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        $term = Like::term($term);

        if ($term === '') {
            return;
        }

        $pattern = Like::contains($term);

        $query->where(function (Builder $query) use ($term, $pattern): void {
            $query->whereLike($query->qualifyColumn('product'), $pattern)
                ->orWhereLike($query->qualifyColumn('type'), $pattern)
                ->orWhereLike($query->qualifyColumn('holder_label'), $pattern)
                ->orWhereLike($query->qualifyColumn('notes'), $pattern)
                ->orWhereIn($query->qualifyColumn('employee_id'), Employee::query()->whereNameLike($term)->select('employees.id'));
        });
    }

    /**
     * Licences that expire from today up to $days days from now, both ends
     * included (the expiry alert of I18 reads this).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function expiringWithin(Builder $query, int $days): void
    {
        $today = now()->startOfDay();

        $query->whereBetween($query->qualifyColumn('expires_at'), [$today->toDateString(), $today->addDays(max($days, 0))->toDateString()]);
    }

    /**
     * Who uses the licence: the employee's name, or the free-text label; null
     * when nobody. Needs `employee` loaded (name columns).
     */
    public function holderName(): ?string
    {
        return $this->employee_id === null ? $this->holder_label : $this->employee?->name;
    }

    public function activityModule(): string
    {
        return 'inventory';
    }

    public function activityProgramId(): ?int
    {
        return $this->activityAttribute('program_id') === null ? null : (int) $this->activityAttribute('program_id');
    }

    public function activityLabel(): string
    {
        return (string) $this->activityAttribute('product');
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
        return [
            'employee_id' => 'holder_changed',
            'holder_label' => 'holder_changed',
        ];
    }

    /**
     * The changed foreign keys by name in both languages, so the timeline
     * reads a city's name instead of an id. The key never appears: it is
     * hidden, so the log's field diff skips it (SaveLicense logs a replaced
     * key as its own entry, with no value). The recorder spreads these
     * properties after the employee names it adds itself, so the employee
     * names are added here too.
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

        if (array_key_exists('employee_id', $changes)) {
            $before = (int) $this->getRawOriginal('employee_id');
            $after = (int) ($this->getAttributes()['employee_id'] ?? 0);
            $employees = app(EmployeeRecipients::class)->names([$before, $after]);

            $names['employee_id'] = [$employees[$before] ?? null, $employees[$after] ?? null];
        }

        return $names === [] ? [] : ['names' => $names];
    }

    /**
     * One side of a change in both languages: a record's name; null when
     * there is no value or the record is gone.
     *
     * @return array{en: string, ar: string}|null
     */
    private function activityNameOf(string $kind, mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        if ($kind === 'program') {
            $name = Program::nameOf($id);

            return $name === '' ? null : ['en' => $name, 'ar' => $name];
        }

        if ($kind === 'asset') {
            $tag = Asset::query()->whereKey($id)->value('asset_tag');

            return $tag === null ? null : ['en' => (string) $tag, 'ar' => (string) $tag];
        }

        $record = City::query()->whereKey($id)->first(['name_en', 'name_ar']);

        return $record === null ? null : ['en' => (string) $record->name_en, 'ar' => (string) $record->name_ar];
    }

    /**
     * Licences are logged, never notified: nobody is told about a change, and
     * the expiry alert is the scanner of I18.
     */
    protected function activityNotifies(): bool
    {
        return false;
    }
}
