<?php

use App\Models\Activity;
use App\Models\NotificationMute;
use App\Models\UserNotification;
use App\Notifications\Alerts\NotificationSettings;
use Carbon\CarbonImmutable;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

require_once __DIR__.'/../Hub/HubHelpers.php';

/*
| Shared builders of the Inventory alert scanner tests (I18). Pest only loads
| *Test.php files, so each test file requires this one. Every test counts days
| on a Monday-to-Friday week; the site default is Sunday to Thursday.
*/

/**
 * Use a Monday-to-Friday working week (the days are counted in working days).
 */
function alertWorkWeek(): void
{
    app(NotificationSettings::class)->save(['working_days' => [1, 2, 3, 4, 5]]);
}

/**
 * Move the clock to $at and return it, for a scanner's scan().
 */
function alertAt(string $at): CarbonImmutable
{
    test()->travelTo(CarbonImmutable::parse($at));

    return CarbonImmutable::now();
}

/**
 * How many notifications the user has received.
 */
function alertCount(User $user): int
{
    return UserNotification::query()->forUser($user)->count();
}

/**
 * The user turns the whole inventory category off.
 */
function alertMuteInventory(User $user): void
{
    NotificationMute::query()->create(['user_id' => $user->id, 'module' => 'inventory']);
}

/**
 * An employee custody opened at $handedAt in $city, for a holder who has a login.
 *
 * @param  array<string, mixed>  $custody
 * @return array{custody: Custody, asset: Asset, holder: User}
 */
function alertHandover(City $city, string $handedAt, array $custody = [], ?User $holder = null): array
{
    $holder ??= hubUser($city, ['inventory.view-own']);

    return Activity::withoutRecording(function () use ($city, $handedAt, $custody, $holder): array {
        $asset = Asset::factory()->forCity($city)->inUse(Employee::query()->findOrFail($holder->employee_id))->create();
        $record = Custody::factory()->open()->create([
            'asset_id' => $asset->id,
            'employee_id' => $holder->employee_id,
            'handed_at' => $handedAt,
            ...$custody,
        ]);

        return ['custody' => $record, 'asset' => $asset, 'holder' => $holder];
    });
}
