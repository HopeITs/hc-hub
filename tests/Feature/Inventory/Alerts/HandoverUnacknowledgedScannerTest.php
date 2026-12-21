<?php

use App\Models\Activity;
use App\Models\UserNotification;
use App\Notifications\Alerts\NotificationSettings;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Notifications\Alerts\HandoverUnacknowledgedScanner;

require_once __DIR__.'/AlertHelpers.php';

/*
| I18: an employee custody nobody has confirmed. More than 7 working days
| after the hand-over the holder is reminded; more than 14 (and for a short
| catch-up window only) the city's IT is told as well. Each stage goes once
| per person, and a new hand-over starts again. Dates: 2026-09-21 is a Monday,
| the working week is Monday to Friday (alertWorkWeek).
*/

beforeEach(function () {
    alertWorkWeek();
    $this->city = City::factory()->create();
    $this->it = hubUser($this->city, ['inventory.view-city', 'inventory.assign']);
});

function scanHandovers(string $at): int
{
    return app(HandoverUnacknowledgedScanner::class)->scan(alertAt($at));
}

test('the holder is reminded after more than 7 working days, once', function () {
    ['holder' => $holder] = alertHandover($this->city, '2026-09-21 09:00:00');

    expect(scanHandovers('2026-09-30 09:00'))->toBe(0)      // 7 working days: not more than 7
        ->and(alertCount($holder))->toBe(0)
        ->and(scanHandovers('2026-10-01 09:00'))->toBe(1)   // 8
        ->and(scanHandovers('2026-10-01 09:15'))->toBe(0)   // second run of the day
        ->and(scanHandovers('2026-10-02 09:00'))->toBe(0)   // next day, same stage
        ->and(alertCount($holder))->toBe(1)
        ->and(alertCount($this->it))->toBe(0);              // IT hears only after 14
});

test('the message names the asset and the number of days', function () {
    ['holder' => $holder, 'asset' => $asset] = alertHandover($this->city, '2026-09-21 09:00:00');

    scanHandovers('2026-10-01 09:00');

    expect(sentencesFor($holder)[0])->toContain($asset->asset_tag)->toContain('8');
});

test('after more than 14 working days the city IT hears too, once', function () {
    ['holder' => $holder] = alertHandover($this->city, '2026-09-21 09:00:00');
    $elsewhere = hubUser(City::factory()->create(), ['inventory.view-city', 'inventory.assign']);

    scanHandovers('2026-10-01 09:00');                      // the reminder

    expect(scanHandovers('2026-10-09 09:00'))->toBe(0)      // 14 working days: not more than 14
        ->and(scanHandovers('2026-10-12 09:00'))->toBe(2)   // 15: holder (escalation) + IT
        ->and(scanHandovers('2026-10-12 09:30'))->toBe(0)
        ->and(alertCount($this->it))->toBe(1)
        ->and(alertCount($holder))->toBe(2)
        ->and(alertCount($elsewhere))->toBe(0);
});

test('a hand-over that was already old on the first scan is not escalated to IT', function () {
    ['holder' => $holder] = alertHandover($this->city, '2026-08-03 09:00:00');

    expect(scanHandovers('2026-10-12 09:00'))->toBe(1)      // the holder's reminder only
        ->and(alertCount($holder))->toBe(1)
        ->and(alertCount($this->it))->toBe(0);
});

test('nothing for a hand-over that is resolved', function () {
    ['holder' => $acknowledged] = alertHandover($this->city, '2026-09-21 09:00:00', ['acknowledged_at' => '2026-09-22 09:00:00']);
    ['holder' => $returned] = alertHandover($this->city, '2026-09-21 09:00:00', ['returned_at' => '2026-09-23 09:00:00', 'open_marker' => null]);

    expect(scanHandovers('2026-10-01 09:00'))->toBe(0)
        ->and(alertCount($acknowledged))->toBe(0)
        ->and(alertCount($returned))->toBe(0);
});

test('a new hand-over of the same asset starts again', function () {
    ['holder' => $holder, 'asset' => $asset, 'custody' => $first] = alertHandover($this->city, '2026-09-21 09:00:00');

    scanHandovers('2026-10-01 09:00');

    $first->update(['returned_at' => '2026-10-02 09:00:00', 'open_marker' => null]);
    $second = Custody::factory()->open()->create(['asset_id' => $asset->id, 'employee_id' => $holder->employee_id, 'handed_at' => '2026-10-05 09:00:00']);

    expect(scanHandovers('2026-10-15 09:00'))->toBe(1)      // 8 working days after the second hand-over
        ->and(alertCount($holder))->toBe(2)
        ->and($second->id)->not->toBe($first->id);
});

test('no alert on a non-working day', function () {
    alertHandover($this->city, '2026-09-21 09:00:00');

    expect(scanHandovers('2026-10-03 09:00'))->toBe(0);     // Saturday
});

test('a holder who turned the inventory category off receives nothing', function () {
    ['holder' => $holder] = alertHandover($this->city, '2026-09-21 09:00:00');
    alertMuteInventory($holder);

    expect(scanHandovers('2026-10-01 09:00'))->toBe(0)
        ->and(UserNotification::query()->forUser($holder)->exists())->toBeFalse();
});

test('a hand-over to a center or a department, or to an employee with no login, is skipped', function () {
    alertHandover($this->city, '2026-09-21 09:00:00', ['holder_type' => 'center', 'employee_id' => null, 'center_id' => Center::factory()->create(['city_id' => $this->city->id])->id]);
    $noLogin = Employee::factory()->create(['city_id' => $this->city->id]);
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inUse($noLogin)->create());
    Custody::factory()->open()->create(['asset_id' => $asset->id, 'employee_id' => $noLogin->id, 'handed_at' => '2026-09-21 09:00:00']);

    expect(scanHandovers('2026-10-01 09:00'))->toBe(0);
});

test('the threshold is the admin setting', function () {
    app(NotificationSettings::class)->save(['inventory_handover_unacknowledged_days' => 2]);
    ['holder' => $holder] = alertHandover($this->city, '2026-09-21 09:00:00');

    expect(scanHandovers('2026-09-23 09:00'))->toBe(0)      // 2 working days
        ->and(scanHandovers('2026-09-24 09:00'))->toBe(1)   // 3
        ->and(alertCount($holder))->toBe(1);
});

test('I19-m7: the IT lookup runs once per city in a scan, however many hand-overs are escalated', function () {
    foreach (range(1, 4) as $i) {
        alertHandover($this->city, '2026-09-21 09:00:00');
    }

    DB::flushQueryLog();
    DB::enableQueryLog();
    $sent = scanHandovers('2026-10-12 09:00');
    $lookups = collect(DB::getQueryLog())->filter(fn (array $q): bool => (str_contains($q['query'], 'employees') && str_contains($q['query'], 'city_id') && str_contains($q['query'], 'users')))->count();
    DB::disableQueryLog();

    expect($sent)->toBeGreaterThan(0)->and($lookups)->toBe(1);
});
