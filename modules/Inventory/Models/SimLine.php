<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Concerns\RecordsActivity;
use App\Notifications\EmployeeRecipients;
use App\Notifications\TracksActivity;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\SimLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\SimNumber;

/**
 * One mobile line of the organisation (contracts §2, I15). `number` is the
 * normalised national form (SimNumber), `operator` follows from it. The
 * holder is an employee or a free-text label, never both; a line with no city
 * is visible only to a user scoped to every city. Written only by
 * SaveSimLine; a line is cancelled, never deleted.
 *
 * @property int $id
 * @property string $number
 * @property string $operator
 * @property string|null $account_name
 * @property SimStatus $status
 * @property string|null $credit_limit
 * @property string|null $balance
 * @property int|null $plan_id
 * @property int|null $city_id
 * @property int|null $center_id
 * @property int|null $employee_id
 * @property string|null $holder_label
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'number', 'operator', 'account_name', 'status', 'credit_limit', 'balance',
    'plan_id', 'city_id', 'center_id', 'employee_id', 'holder_label', 'notes',
])]
#[UseFactory(SimLineFactory::class)]
class SimLine extends Model implements TracksActivity
{
    /** @use HasFactory<SimLineFactory> */
    use HasFactory;

    use RecordsActivity;

    /**
     * The operators a line can belong to, as stored (labels: `inventory.sims.operators.*`).
     *
     * @var list<string>
     */
    public const array OPERATORS = ['syriatel', 'mtn'];

    /**
     * The changed fields the activity log names in both languages, by the
     * kind of value they hold.
     *
     * @var array<string, string>
     */
    private const array ActivityNamedFields = [
        'status' => 'status',
        'operator' => 'operator',
        'plan_id' => 'plan',
        'city_id' => 'city',
        'center_id' => 'center',
    ];

    protected $table = 'inventory_sim_lines';

    /**
     * Mirror the nullable columns so a line that has not been round-tripped
     * through the database still reports them under strict mode.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'account_name' => null,
        'credit_limit' => null,
        'balance' => null,
        'plan_id' => null,
        'city_id' => null,
        'center_id' => null,
        'employee_id' => null,
        'holder_label' => null,
        'notes' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SimStatus::class,
            'credit_limit' => 'decimal:2',
            'balance' => 'decimal:2',
            'plan_id' => 'integer',
            'city_id' => 'integer',
            'center_id' => 'integer',
            'employee_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SimPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SimPlan::class, 'plan_id');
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
     * The employee who holds the line, when it is not a labelled shared line.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The lines $user may see: those in the cities where they hold
     * `inventory.sims.manage` (AssetAccess, as for assets). A user scoped to
     * every city sees every line, those with no city included; anyone else
     * never sees a line with no city. Only where-clauses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $cityIds = app(AssetAccess::class)->cityIds($user, 'inventory.sims.manage');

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
     * Lines whose number (typed in any spelling, a part of it too), holder
     * label, account name or holder employee's name contains $term.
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
        // A term with letters ("Hope 4g") is a name, not a number: its stray digits must not match every line.
        $digits = preg_match('/\p{L}/u', $term) === 1 ? '' : SimNumber::digits($term);

        $query->where(function (Builder $query) use ($term, $pattern, $digits): void {
            $query->whereLike($query->qualifyColumn('holder_label'), $pattern)
                ->orWhereLike($query->qualifyColumn('account_name'), $pattern)
                ->orWhereIn($query->qualifyColumn('employee_id'), Employee::query()->whereNameLike($term)->select('employees.id'));

            if ($digits !== '') {
                $query->orWhereLike($query->qualifyColumn('number'), '%'.$digits.'%');
            }
        });
    }

    /**
     * Who holds the line: the employee's name, or the free-text label; null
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
        return null;
    }

    public function activityLabel(): string
    {
        return (string) $this->activityAttribute('number');
    }

    /**
     * @return list<string>
     */
    public function activityEmployeeFields(): array
    {
        return ['employee_id'];
    }

    /**
     * A new status wins over a new holder when both change in one save.
     *
     * @return array<string, string>
     */
    public function activityEvents(): array
    {
        return [
            'status' => 'status_changed',
            'employee_id' => 'holder_changed',
            'holder_label' => 'holder_changed',
        ];
    }

    /**
     * The changed enum and foreign-key fields by name in both languages, so
     * the timeline reads "Suspended" or a plan's name instead of a key or an
     * id. The recorder spreads these properties after the employee names it
     * adds itself, so a `names` key here would replace them: the employee
     * names are added here too (as Asset does).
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
     * One side of a change in both languages: an enum or operator label, or a
     * record's name; null when there is no value or the record is gone.
     *
     * @return array{en: string, ar: string}|null
     */
    private function activityNameOf(string $kind, mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $label = fn (string $key): array => [
            'en' => (string) __($key, [], 'en'),
            'ar' => (string) __($key, [], 'ar'),
        ];

        if ($kind === 'status') {
            return $label('enums.inventory.sim_status.'.$value);
        }

        if ($kind === 'operator') {
            return $label('inventory.sims.operators.'.$value);
        }

        $id = (int) $value;

        if ($kind === 'plan') {
            $name = SimPlan::query()->whereKey($id)->value('name');

            return $name === null ? null : ['en' => (string) $name, 'ar' => (string) $name];
        }

        $record = $kind === 'city'
            ? City::query()->whereKey($id)->first(['name_en', 'name_ar'])
            : Center::query()->whereKey($id)->first(['name_en', 'name_ar']);

        return $record === null ? null : ['en' => (string) $record->name_en, 'ar' => (string) $record->name_ar];
    }

    /**
     * Lines are logged, never notified: nobody is told about a SIM change.
     */
    protected function activityNotifies(): bool
    {
        return false;
    }
}
