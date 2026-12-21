<?php

use App\Models\Activity;
use App\Models\UserNotification;
use App\Notifications\Alerts\NotificationSettings;
use Modules\Core\Models\City;
use Modules\Inventory\Models\License;
use Modules\Inventory\Notifications\Alerts\LicenseExpiringScanner;

require_once __DIR__.'/AlertHelpers.php';

/*
| I18: a licence 30 days and then 7 days from its end goes to the users who
| hold `inventory.licenses.manage` in its city (for a licence with no city: in
| any city), once per stage. The key never leaves the database. 2026-09-21 is a
| Monday; the working week is Monday to Friday (alertWorkWeek).
*/

beforeEach(function () {
    alertWorkWeek();
    $this->city = City::factory()->create();
    $this->manager = hubUser($this->city, ['inventory.view-city', 'inventory.licenses.manage']);
});

/**
 * A licence of $this->city ending on $expiresAt.
 */
function expiringLicense(?string $expiresAt, ?City $city = null): License
{
    return Activity::withoutRecording(fn (): License => License::factory()->forCity($city ?? test()->city)->create(['product' => 'Testguard', 'expires_at' => $expiresAt]));
}

function scanLicenses(string $at): int
{
    return app(LicenseExpiringScanner::class)->scan(alertAt($at));
}

test('a licence is announced at 30 days and again at 7 days, once each', function () {
    expiringLicense('2026-10-21');

    expect(scanLicenses('2026-09-20 09:00'))->toBe(0)       // 31 days left: not yet (Sunday is off anyway)
        ->and(scanLicenses('2026-09-21 09:00'))->toBe(1)    // 30
        ->and(scanLicenses('2026-09-21 09:30'))->toBe(0)
        ->and(scanLicenses('2026-09-28 09:00'))->toBe(0)    // 23
        ->and(scanLicenses('2026-10-14 09:00'))->toBe(1)    // 7
        ->and(scanLicenses('2026-10-15 09:00'))->toBe(0)    // 6, already told
        ->and(alertCount($this->manager))->toBe(2);
});

test('a licence first seen inside the last week gets one alert, not two', function () {
    expiringLicense('2026-10-21');

    expect(scanLicenses('2026-10-16 09:00'))->toBe(1)       // 5 days left
        ->and(scanLicenses('2026-10-19 09:00'))->toBe(0)
        ->and(alertCount($this->manager))->toBe(1);
});

test('the message names the product, the date and the days left, and never the key', function () {
    $license = expiringLicense('2026-10-21');

    scanLicenses('2026-09-21 09:00');

    $notification = UserNotification::query()->forUser($this->manager)->firstOrFail();

    expect(sentencesFor($this->manager)[0])->toContain('Testguard')->toContain('30')
        ->and(json_encode($notification->data))->not->toContain('TEST-KEY')->not->toContain((string) $license->license_key);
});

test('nothing for a licence that is far away, already over, undated or renewed past the window', function () {
    expiringLicense('2026-10-22');                          // 31 days
    expiringLicense('2026-09-20');                          // ended yesterday
    expiringLicense(null);
    $renewed = expiringLicense('2026-10-21');
    $renewed->update(['expires_at' => '2027-10-21']);

    expect(scanLicenses('2026-09-21 09:00'))->toBe(0)
        ->and(alertCount($this->manager))->toBe(0);
});

test('a renewed licence that is about to end again starts over', function () {
    $license = expiringLicense('2026-10-21');
    scanLicenses('2026-09-21 09:00');

    $license->update(['expires_at' => '2026-11-20']);

    expect(scanLicenses('2026-10-21 09:00'))->toBe(1)       // 30 days before the new end
        ->and(alertCount($this->manager))->toBe(2);
});

test('only managers of its city are told; a licence with no city goes to managers anywhere', function () {
    $other = hubUser(City::factory()->create(), ['inventory.view-city', 'inventory.licenses.manage']);
    $everywhere = hubUser(City::factory()->create(), ['inventory.view-all', 'inventory.licenses.manage']);
    $viewer = hubUser($this->city, ['inventory.view-city']);
    expiringLicense('2026-10-21');

    expect(scanLicenses('2026-09-21 09:00'))->toBe(2)
        ->and(alertCount($this->manager))->toBe(1)
        ->and(alertCount($everywhere))->toBe(1)
        ->and(alertCount($other))->toBe(0)
        ->and(alertCount($viewer))->toBe(0);

    expiringLicense('2026-10-21', null)->forceFill(['city_id' => null])->save();
    $unplaced = License::query()->whereNull('city_id')->count();

    expect($unplaced)->toBe(1)
        ->and(scanLicenses('2026-09-22 09:00'))->toBe(3)    // manager, other, everywhere
        ->and(alertCount($other))->toBe(1);
});

test('no alert on a non-working day', function () {
    expiringLicense('2026-10-21');

    expect(scanLicenses('2026-09-20 09:00'))->toBe(0);      // Sunday
});

test('a manager who turned the inventory category off receives nothing', function () {
    expiringLicense('2026-10-21');
    alertMuteInventory($this->manager);

    expect(scanLicenses('2026-09-21 09:00'))->toBe(0);
});

test('the stages are the admin setting', function () {
    app(NotificationSettings::class)->save(['inventory_license_expiring_days' => [14]]);
    expiringLicense('2026-10-21');

    expect(scanLicenses('2026-09-21 09:00'))->toBe(0)       // 30 days left
        ->and(scanLicenses('2026-10-07 09:00'))->toBe(1);   // 14
});
