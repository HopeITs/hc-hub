<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Sims;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Exceptions\InvalidSimData;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\SimNumber;

/**
 * Creates or edits a SIM line (contracts §5 style, I15): the one writer of the
 * register's lines, used by the page and by the importer. The number is
 * normalised and its operator derived; the holder is an employee or a label,
 * never both; the plan must be of the line's operator and active (or already
 * the line's); the center must be in the city; a user scoped to some cities
 * cannot save a line with no city or in another city. There is no delete: a
 * line ends as `cancelled`.
 */
final class SaveSimLine
{
    /**
     * The keys read from $data; anything else is ignored. On create an absent
     * key is null (status: active); on edit an absent key is left as it is.
     */
    public const array FIELDS = [
        'number', 'status', 'account_name', 'credit_limit', 'balance',
        'plan_id', 'city_id', 'center_id', 'employee_id', 'holder_label', 'notes',
    ];

    public function __construct(private readonly AssetAccess $access) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidSimData
     */
    public function handle(User $actor, array $data, ?SimLine $line = null): SimLine
    {
        $guard = Gate::forUser($actor);
        $cityId = array_key_exists('city_id', $data) ? $this->idOrNull($data['city_id']) : $line?->city_id;

        if ($line === null) {
            $guard->authorize('create', [SimLine::class, $cityId]);
        } else {
            $guard->authorize('update', $line);

            if (array_key_exists('city_id', $data) && $cityId !== $line->city_id) {
                $guard->authorize('create', [SimLine::class, $cityId]);
            }
        }

        // A line with no city belongs to nobody in particular: only a user scoped to every city may keep one.
        $guard->allowIf($cityId !== null || $this->access->cityIds($actor, 'inventory.sims.manage') === null);

        try {
            return DB::transaction(fn (): SimLine => $this->save($data, $line));
        } catch (QueryException $failure) {
            if ($this->isDuplicateNumber($failure)) {
                throw InvalidSimData::duplicateNumber();
            }

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(array $data, ?SimLine $line): SimLine
    {
        $locked = $line === null ? new SimLine : SimLine::query()->lockForUpdate()->findOrFail($line->id);
        $has = fn (string $key): bool => $line === null || array_key_exists($key, $data);
        $attributes = [];

        if ($has('number')) {
            $number = SimNumber::normalise((string) ($data['number'] ?? ''));
            $operator = $number === null ? null : SimNumber::operatorOf($number);

            if ($number === null || $operator === null) {
                throw InvalidSimData::notAMobileNumber();
            }

            if (SimLine::query()->where('number', $number)->when($locked->exists, fn ($query) => $query->whereKeyNot($locked->id))->exists()) {
                throw InvalidSimData::duplicateNumber();
            }

            $attributes['number'] = $number;
            $attributes['operator'] = $operator;
        }

        if ($has('status')) {
            $status = $data['status'] ?? SimStatus::Active;
            $attributes['status'] = $status instanceof SimStatus ? $status : SimStatus::from((string) $status);
        }

        foreach (['account_name', 'notes'] as $key) {
            if ($has($key)) {
                $attributes[$key] = $this->textOrNull($data[$key] ?? null);
            }
        }

        foreach (['credit_limit', 'balance'] as $key) {
            if ($has($key)) {
                $attributes[$key] = $this->amountOrNull($data[$key] ?? null);
            }
        }

        $cityId = $has('city_id') ? $this->idOrNull($data['city_id'] ?? null) : $locked->city_id;

        if ($has('city_id')) {
            $attributes['city_id'] = $cityId === null ? null : City::query()->findOrFail($cityId)->id;
        }

        if ($has('center_id') || $has('city_id')) {
            $centerId = $has('center_id') ? $this->idOrNull($data['center_id'] ?? null) : $locked->center_id;

            if ($centerId !== null && ($cityId === null || ! Center::query()->whereKey($centerId)->where('city_id', $cityId)->exists())) {
                throw InvalidSimData::centerOutsideCity();
            }

            $attributes['center_id'] = $centerId;
        }

        if ($has('employee_id') || $has('holder_label')) {
            $employeeId = $has('employee_id') ? $this->idOrNull($data['employee_id'] ?? null) : $locked->employee_id;
            $label = $has('holder_label') ? $this->textOrNull($data['holder_label'] ?? null) : $locked->holder_label;

            if ($employeeId !== null && $label !== null) {
                throw InvalidSimData::holderBoth();
            }

            if ($employeeId !== null && ! Employee::query()->whereKey($employeeId)->exists()) {
                throw InvalidSimData::unknownEmployee();
            }

            $attributes['employee_id'] = $employeeId;
            $attributes['holder_label'] = $label;
        }

        if ($has('plan_id') || $has('number')) {
            $planId = $has('plan_id') ? $this->idOrNull($data['plan_id'] ?? null) : $locked->plan_id;
            $operator = $attributes['operator'] ?? $locked->operator;

            if ($planId !== null) {
                $plan = SimPlan::query()->findOrFail($planId);

                if ($plan->operator !== $operator) {
                    throw InvalidSimData::planOfAnotherOperator();
                }

                if (! $plan->is_active && $plan->id !== $locked->plan_id) {
                    throw InvalidSimData::planInactive();
                }
            }

            $attributes['plan_id'] = $planId;
        }

        $locked->fill($attributes)->save();

        return $locked;
    }

    private function isDuplicateNumber(QueryException $failure): bool
    {
        return $failure->getCode() === '23000' && str_contains($failure->getMessage(), 'inv_sim_lines_number_uq');
    }

    private function idOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function textOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function amountOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' || ! is_numeric($text) ? null : $text;
    }
}
