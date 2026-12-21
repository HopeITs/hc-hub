<?php

use App\Models\Activity;
use App\Models\Permission;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\Transfer;

/*
| Shared builders of the Inventory hub tests (work items, Desk panel, search,
| timeline, subject links). Pest only loads *Test.php files, so each test file
| requires this one.
*/

/**
 * A signed-in user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function hubUser(City $city, array $permissions, ?Employee $employee = null, string $locale = 'en'): User
{
    return Activity::withoutRecording(function () use ($city, $permissions, $employee, $locale): User {
        $employee ??= Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id, 'locale' => $locale]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * An asset the employee holds now, with its open custody.
 *
 * @param  array<string, mixed>  $attributes
 */
function hubHold(Employee $employee, City $city, bool $acknowledged = false, array $attributes = []): Asset
{
    return Activity::withoutRecording(function () use ($employee, $city, $acknowledged, $attributes): Asset {
        $asset = Asset::factory()->forCity($city)->inUse($employee)->create($attributes);
        $custody = Custody::factory()->open();

        if ($acknowledged) {
            $custody = $custody->acknowledged();
        }

        $custody->create(['asset_id' => $asset->id, 'employee_id' => $employee->id]);

        return $asset;
    });
}

/**
 * A transfer in transit from one city to another, carrying $items assets.
 */
function hubInTransit(City $from, City $to, int $items = 1): Transfer
{
    return Activity::withoutRecording(function () use ($from, $to, $items): Transfer {
        $assets = Asset::factory()->forCity($from)->inStock()->count($items)->create();

        return Transfer::factory()->inTransit()->holding($assets)->create(['from_city_id' => $from->id, 'to_city_id' => $to->id]);
    });
}

/**
 * A pending disposal request of a broken asset of $city, made by $requester.
 */
function hubPendingDisposal(City $city, User $requester): Disposal
{
    return Activity::withoutRecording(fn (): Disposal => Disposal::factory()->pending()->create([
        'asset_id' => Asset::factory()->forCity($city)->broken()->create(['purchase_price' => '1234.50', 'currency' => 'USD'])->id,
        'requested_by' => $requester->id,
    ]));
}

/**
 * What the next request would see: the module's per-request memo starts empty.
 */
function hubNextRequest(): void
{
    app()->forgetScopedInstances();
}

/**
 * The employee record behind a user (read without a lazy load).
 */
function hubEmployee(User $user): Employee
{
    return Employee::query()->findOrFail($user->employee_id);
}
