<?php

declare(strict_types=1);

namespace Modules\Tracking\Support;

use App\Models\Permission;
use App\Support\Slots;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Tracking\Enums\MealCoverageScope;
use Modules\Tracking\Models\MealCoverageAssignment;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Support\Reporting\ReportPlace;

/**
 * Who validates a project's monthly reports (contracts §12.3, D-12/D-12a).
 * Every answer is an HR employee id; map it to a user with
 * EmployeeRecipients::usersFor().
 */
final class MealCoverage
{
    /**
     * The MEAL officer of a place: its own officer, else its governorate's,
     * whichever is active in HR and can approve reports (an account with
     * reports.approve, not the General Manager's); never the MEAL Manager
     * standing in. An assigned officer who cannot approve counts as no
     * officer, so Send is blocked instead of a sent report getting stuck.
     * Every governorate must have one before a report of it can be sent
     * (Rami's answers, 2026-12-04).
     */
    public static function officerForPlace(ReportPlace $place): ?int
    {
        $placeOfficer = $place->isUnset() ? null : MealCoverageAssignment::query()
            ->where('scope_key', 'place:'.$place->key())
            ->value('employee_id');
        $candidates = array_values(array_filter([
            $placeOfficer === null ? null : (int) $placeOfficer,
            self::officerOfCity($place->cityId),
        ], fn (?int $id): bool => $id !== null));

        $active = self::actingEmployeeIds($candidates);

        foreach ($candidates as $id) {
            if (in_array($id, $active, true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Who answers for a place's reports: its officer, its governorate's, else
     * the MEAL Manager slot holder; the first who is active in HR and can
     * approve (actingEmployeeIds()).
     */
    public static function responsibleForPlace(ReportPlace $place): ?int
    {
        return self::responsibleForPlaces([$place])[0];
    }

    /**
     * The responsible officer of every given place, under the caller's keys, in a
     * fixed number of queries (place rows, governorate rows, the manager slot,
     * one HR lookup and one approver lookup) however many places there are.
     *
     * @param  array<array-key, ReportPlace>  $places
     * @return array<array-key, int|null> the same keys as $places
     */
    public static function responsibleForPlaces(array $places): array
    {
        $byKey = $places;

        if ($byKey === []) {
            return [];
        }

        $placeOfficers = MealCoverageAssignment::query()
            ->whereIn('scope_key', array_values(array_unique(array_map(fn (ReportPlace $place): string => 'place:'.$place->key(), $byKey))))
            ->pluck('employee_id', 'scope_key');
        $cityOfficers = MealCoverageAssignment::query()
            ->where('scope_type', MealCoverageScope::City)
            ->whereIn('city_id', array_values(array_unique(array_map(fn (ReportPlace $place): int => $place->cityId, $byKey))))
            ->pluck('employee_id', 'city_id');
        $manager = self::mealManagerEmployeeId();

        $candidates = [];
        foreach ($byKey as $key => $place) {
            $placeOfficer = $place->isUnset() ? null : $placeOfficers->get('place:'.$place->key());
            $cityOfficer = $cityOfficers->get($place->cityId);
            $candidates[$key] = array_values(array_filter([
                $placeOfficer === null ? null : (int) $placeOfficer,
                $cityOfficer === null ? null : (int) $cityOfficer,
                $manager,
            ], fn (?int $id): bool => $id !== null));
        }

        $active = self::actingEmployeeIds(array_merge(...array_values($candidates)));

        return array_map(function (array $ids) use ($active): ?int {
            foreach ($ids as $id) {
                if (in_array($id, $active, true)) {
                    return $id;
                }
            }

            return null;
        }, $candidates);
    }

    /** @return list<int> */
    public static function responsibleForLocation(ProposalLocation $row): array
    {
        $row->loadMissing('centers');
        $centers = $row->city_wide || $row->centers->isEmpty()
            ? [null]
            : $row->centers->pluck('center_id')->all();
        $officers = [];

        foreach ($centers as $center) {
            $officer = self::responsibleForPlace(new ReportPlace(
                $row->city_id,
                (int) $row->program_id,
                $center === null ? null : (int) $center,
                $row->city_wide,
            ));
            if ($officer !== null) {
                $officers[$officer] = $officer;
            }
        }

        return array_values($officers);
    }

    public static function covers(int $employeeId, ReportPlace $place): bool
    {
        return self::responsibleForPlace($place) === $employeeId;
    }

    /**
     * Select direct place assignments and governorate coverage only where
     * there is no explicit place assignment. Officers who are inactive in HR
     * or cannot approve (actingEmployeeIds()) cover nothing, so their places
     * count as unassigned.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scopeCoveredBy(Builder $query, int $employeeId, bool $includeUnassigned = false): Builder
    {
        self::constrainPlaceColumns($query, $employeeId, $query->getModel()->qualifyColumn(...), $includeUnassigned);

        return $query;
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query
     * @param  callable(string): string  $column
     */
    public static function constrainPlaceColumns(Builder|QueryBuilder $query, int $employeeId, callable $column, bool $includeUnassigned = false): void
    {
        $active = self::actingEmployeeIds(array_values(MealCoverageAssignment::query()
            ->whereIn('scope_type', ['city', 'place'])->distinct()->pluck('employee_id')->map(intval(...))->all()));
        $manager = self::mealManagerEmployeeId();
        $allowUnassigned = $includeUnassigned && ($manager === null || self::activeEmployeeIds([$manager]) === []);
        $atPlace = static function (QueryBuilder $place) use ($column, $active): void {
            $place->selectRaw('1')->from('meal_coverages as place_coverage')
                ->where('place_coverage.scope_type', 'place')->whereIn('place_coverage.employee_id', $active)
                ->whereColumn('place_coverage.city_id', $column('city_id'))
                ->whereColumn('place_coverage.program_id', $column('program_id'))
                ->whereColumn('place_coverage.city_wide', $column('city_wide'))
                ->where(fn (QueryBuilder $target) => $target
                    ->whereColumn('place_coverage.center_id', $column('center_id'))
                    ->orWhere(fn (QueryBuilder $field) => $field->where('place_coverage.city_wide', true)
                        ->whereNull('place_coverage.center_id')->whereNull($column('center_id'))));
        };

        $query->where(function (Builder|QueryBuilder $result) use ($column, $employeeId, $atPlace, $active, $allowUnassigned): void {
            $result->whereExists(function (QueryBuilder $coverage) use ($column, $employeeId, $atPlace, $active): void {
                $coverage->selectRaw('1')->from('meal_coverages as coverage')
                    ->where('coverage.employee_id', $employeeId)
                    ->whereIn('coverage.employee_id', $active)
                    ->whereColumn('coverage.city_id', $column('city_id'))
                    ->where(fn (QueryBuilder $scope) => $scope
                        ->where(fn (QueryBuilder $direct) => $direct->where('coverage.scope_type', 'place')
                            ->whereExists(fn (QueryBuilder $place) => $atPlace($place->whereColumn('place_coverage.id', 'coverage.id'))))
                        ->orWhere(fn (QueryBuilder $city) => $city->where('coverage.scope_type', 'city')->whereNotExists($atPlace)));
            });

            if ($allowUnassigned) {
                $result->orWhere(fn (Builder|QueryBuilder $unassigned) => $unassigned
                    ->whereNotExists($atPlace)
                    ->whereNotExists(fn (QueryBuilder $city) => $city->selectRaw('1')->from('meal_coverages as city_coverage')
                        ->where('city_coverage.scope_type', 'city')
                        ->whereIn('city_coverage.employee_id', $active)
                        ->whereColumn('city_coverage.city_id', $column('city_id'))));
            }
        });
    }

    /**
     * The officer assigned to a governorate, active or not.
     */
    public static function officerOfCity(int $cityId): ?int
    {
        $employeeId = MealCoverageAssignment::query()->where('scope_type', MealCoverageScope::City)->where('city_id', $cityId)->value('employee_id');

        return $employeeId === null ? null : (int) $employeeId;
    }

    /**
     * The MEAL Manager slot holder (contracts §9), null when the slot is
     * vacant. One meaning of vacant for every caller: Slots::holderOf().
     */
    public static function mealManagerEmployeeId(): ?int
    {
        return Slots::holderOf('meal_manager');
    }

    /**
     * Which of the given employees are active in HR (one HR query).
     *
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    public static function activeEmployeeIds(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return array_values(Employee::query()
            ->whereKey(array_values(array_unique($employeeIds)))
            ->where('is_active', true)
            ->pluck('id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all());
    }

    /**
     * Which of the given employees can act on a place's reports: active in
     * HR and able to approve (approverEmployeeIds()). Every officer lookup
     * and queue scope here uses it, so an assigned officer who cannot
     * approve is skipped the same way everywhere.
     *
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    public static function actingEmployeeIds(array $employeeIds): array
    {
        return array_values(array_intersect(self::activeEmployeeIds($employeeIds), self::approverEmployeeIds($employeeIds)));
    }

    /**
     * Which of the given employees have an account that may approve monthly
     * reports: reports.approve, and not the General Manager (who never
     * validates). One query.
     *
     * @param  list<int>  $employeeIds
     * @return list<int>
     */
    public static function approverEmployeeIds(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return array_values(array_unique(self::approvers()
            ->whereIn('employee_id', array_values(array_unique($employeeIds)))
            ->pluck('employee_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all()));
    }

    /**
     * The people who may be made a MEAL officer: active in HR, with an
     * active account that may approve reports (approverEmployeeIds()).
     * Pass employee ids to check only those.
     *
     * @param  list<int>|null  $employeeIds
     * @return list<int>
     */
    public static function eligibleOfficerEmployeeIds(?array $employeeIds = null): array
    {
        $approvers = array_values(array_unique(self::approvers()
            ->when($employeeIds !== null, fn (Builder $query) => $query->whereIn('employee_id', $employeeIds))
            ->withActiveAccount()
            ->pluck('employee_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all()));

        return self::activeEmployeeIds($approvers);
    }

    /**
     * Users with an employee who hold reports.approve and are not the
     * General Manager; none while the permission is not set up.
     *
     * @return Builder<User>
     */
    private static function approvers(): Builder
    {
        if (! Permission::query()->where('name', 'reports.approve')->exists()) {
            return User::query()->whereRaw('1 = 0');
        }

        return User::permission('reports.approve')
            ->whereNotNull('employee_id')
            ->whereDoesntHave('roles', fn (Builder $role) => $role->where('name', 'General Manager'));
    }
}
