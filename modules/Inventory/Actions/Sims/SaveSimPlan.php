<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Sims;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Exceptions\InvalidSimData;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;

/**
 * Creates or edits a plan of the shared SIM catalogue (I15). A plan is
 * retired with `is_active = false`, never deleted. (operator, name) is unique;
 * a plan that lines are on cannot move to another operator.
 */
final class SaveSimPlan
{
    /**
     * The keys read from $data; anything else is ignored. On create an absent
     * key is null (is_active: true); on edit an absent key is left as it is.
     */
    public const array FIELDS = ['operator', 'name', 'price', 'data', 'sms', 'minutes', 'is_active'];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidSimData
     */
    public function handle(User $actor, array $data, ?SimPlan $plan = null): SimPlan
    {
        Gate::forUser($actor)->authorize('managePlans', SimLine::class);

        try {
            return DB::transaction(fn (): SimPlan => $this->save($data, $plan));
        } catch (QueryException $failure) {
            if ($failure->getCode() === '23000' && str_contains($failure->getMessage(), 'inv_sim_plans_operator_name_uq')) {
                throw InvalidSimData::duplicatePlan();
            }

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(array $data, ?SimPlan $plan): SimPlan
    {
        $locked = $plan === null ? new SimPlan : SimPlan::query()->lockForUpdate()->findOrFail($plan->id);
        $has = fn (string $key): bool => $plan === null || array_key_exists($key, $data);
        $attributes = [];

        if ($has('operator')) {
            $operator = (string) ($data['operator'] ?? '');

            if (! in_array($operator, SimLine::OPERATORS, true)) {
                throw InvalidSimData::unknownOperator();
            }

            if ($locked->exists && $operator !== $locked->operator && $locked->lines()->exists()) {
                throw InvalidSimData::planInUse();
            }

            $attributes['operator'] = $operator;
        }

        if ($has('name')) {
            $attributes['name'] = trim((string) ($data['name'] ?? ''));
        }

        $operator = $attributes['operator'] ?? $locked->operator;
        $name = $attributes['name'] ?? $locked->name;

        if (SimPlan::query()->where('operator', $operator)->where('name', $name)->when($locked->exists, fn ($query) => $query->whereKeyNot($locked->id))->exists()) {
            throw InvalidSimData::duplicatePlan();
        }

        foreach (['data', 'sms', 'minutes'] as $key) {
            if ($has($key)) {
                $text = trim((string) ($data[$key] ?? ''));
                $attributes[$key] = $text === '' ? null : $text;
            }
        }

        if ($has('price')) {
            $price = trim((string) ($data['price'] ?? ''));
            $attributes['price'] = $price === '' || ! is_numeric($price) ? null : $price;
        }

        if ($has('is_active')) {
            $attributes['is_active'] = (bool) ($data['is_active'] ?? true);
        }

        $locked->fill($attributes)->save();

        return $locked;
    }
}
