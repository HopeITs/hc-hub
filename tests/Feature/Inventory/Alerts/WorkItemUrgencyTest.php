<?php

use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Support\Inbox\HandoverWorkItems;
use Modules\Inventory\Support\Inbox\IncomingTransferWorkItems;

require_once __DIR__.'/AlertHelpers.php';

/*
| I18: "Waiting on me" marks a hand-over urgent once it is past the reminder
| threshold (7 working days) and an incoming transfer once it is past the
| stuck threshold (14), the same days the alert scanners use. Monday to Friday week.
*/

beforeEach(function () {
    alertWorkWeek();
    $this->city = City::factory()->create();
});

/**
 * The urgent flag of every item the source lists for the user, at the given moment.
 *
 * @param  class-string  $source
 * @return list<bool>
 */
function urgencyOf(string $source, User $user, string $at): array
{
    alertAt($at);
    app()->forgetScopedInstances();

    return array_map(fn (array $item): bool => $item['urgent'], app($source)->items($user));
}

test('a hand-over is urgent past 7 working days', function () {
    ['holder' => $holder] = alertHandover($this->city, '2026-09-21 09:00:00');

    expect(urgencyOf(HandoverWorkItems::class, $holder, '2026-09-30 09:00'))->toBe([false])   // 7
        ->and(urgencyOf(HandoverWorkItems::class, $holder, '2026-10-01 09:00'))->toBe([true]); // 8
});

test('an incoming transfer is urgent past 14 working days', function () {
    $to = City::factory()->create();
    $user = hubUser($to, ['inventory.view-city', 'inventory.transfer']);
    $transfer = hubInTransit($this->city, $to);
    $transfer->forceFill(['sent_at' => '2026-09-21 09:00:00'])->save();

    expect(urgencyOf(IncomingTransferWorkItems::class, $user, '2026-10-09 09:00'))->toBe([false])  // 14
        ->and(urgencyOf(IncomingTransferWorkItems::class, $user, '2026-10-12 09:00'))->toBe([true]); // 15
});
