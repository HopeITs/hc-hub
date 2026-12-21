<?php

use App\Models\Activity;
use App\Notifications\Alerts\NotificationSettings;
use Modules\Core\Models\City;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Notifications\Alerts\TransferStuckScanner;

require_once __DIR__.'/AlertHelpers.php';

/*
| I18: a shipment still in transit more than 14 working days after it was sent
| goes to the person who sent it and to the destination city's IT, once. 2026-09-21
| is a Monday and the working week is Monday to Friday (alertWorkWeek).
*/

beforeEach(function () {
    alertWorkWeek();
    $this->from = City::factory()->create();
    $this->to = City::factory()->create();
    $this->sender = hubUser($this->from, ['inventory.view-city', 'inventory.transfer']);
    $this->destinationIt = hubUser($this->to, ['inventory.view-city', 'inventory.transfer']);
});

/**
 * A transfer sent by $this->sender at $sentAt (one asset on it).
 *
 * @param  array<string, mixed>  $attributes
 */
function stuckTransfer(string $sentAt, array $attributes = []): Transfer
{
    return Activity::withoutRecording(fn (): Transfer => tap(hubInTransit(test()->from, test()->to), fn (Transfer $transfer) => $transfer->forceFill([
        'sent_by' => test()->sender->id,
        'sent_at' => $sentAt,
        ...$attributes,
    ])->save()));
}

function scanTransfers(string $at): int
{
    return app(TransferStuckScanner::class)->scan(alertAt($at));
}

test('after more than 14 working days in transit the sender and the destination IT are told, once', function () {
    stuckTransfer('2026-09-21 09:00:00');
    $elsewhere = hubUser(City::factory()->create(), ['inventory.view-city', 'inventory.transfer']);

    expect(scanTransfers('2026-10-09 09:00'))->toBe(0)       // 14 working days: not more than 14
        ->and(scanTransfers('2026-10-12 09:00'))->toBe(2)    // 15
        ->and(scanTransfers('2026-10-12 09:30'))->toBe(0)
        ->and(scanTransfers('2026-10-13 09:00'))->toBe(0)
        ->and(alertCount($this->sender))->toBe(1)
        ->and(alertCount($this->destinationIt))->toBe(1)
        ->and(alertCount($elsewhere))->toBe(0);
});

test('the message names the transfer and the number of days', function () {
    $transfer = stuckTransfer('2026-09-21 09:00:00');

    scanTransfers('2026-10-12 09:00');

    expect(sentencesFor($this->sender)[0])->toContain($transfer->reference)->toContain('15');
});

test('nothing for a transfer that is received, cancelled or still a draft', function () {
    stuckTransfer('2026-09-21 09:00:00', ['status' => TransferStatus::Received, 'received_at' => '2026-09-25 09:00:00', 'received_by' => $this->destinationIt->id]);
    stuckTransfer('2026-09-21 09:00:00', ['status' => TransferStatus::Cancelled]);
    stuckTransfer('2026-09-21 09:00:00', ['status' => TransferStatus::Draft, 'sent_at' => null, 'sent_by' => null]);

    expect(scanTransfers('2026-10-12 09:00'))->toBe(0)
        ->and(alertCount($this->sender))->toBe(0)
        ->and(alertCount($this->destinationIt))->toBe(0);
});

test('a transfer that is sent again later starts again', function () {
    $transfer = stuckTransfer('2026-09-21 09:00:00');
    scanTransfers('2026-10-12 09:00');

    $transfer->forceFill(['sent_at' => '2026-10-13 09:00:00'])->save();

    expect(scanTransfers('2026-11-03 09:00'))->toBe(2)       // 15 working days after the new date
        ->and(alertCount($this->sender))->toBe(2);
});

test('no alert on a non-working day', function () {
    stuckTransfer('2026-09-21 09:00:00');

    expect(scanTransfers('2026-10-17 09:00'))->toBe(0);      // Saturday
});

test('people who turned the inventory category off receive nothing', function () {
    stuckTransfer('2026-09-21 09:00:00');
    alertMuteInventory($this->sender);
    alertMuteInventory($this->destinationIt);

    expect(scanTransfers('2026-10-12 09:00'))->toBe(0)
        ->and(alertCount($this->sender))->toBe(0)
        ->and(alertCount($this->destinationIt))->toBe(0);
});

test('the threshold is the admin setting', function () {
    app(NotificationSettings::class)->save(['inventory_transfer_stuck_days' => 3]);
    stuckTransfer('2026-09-21 09:00:00');

    expect(scanTransfers('2026-09-24 09:00'))->toBe(0)       // 3 working days
        ->and(scanTransfers('2026-09-25 09:00'))->toBe(2);   // 4
});
