<?php

use App\Support\Desk\Panels;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Support\Desk\InventoryPanels;
use Modules\Inventory\Support\Desk\InventoryQueues;

require_once __DIR__.'/HubHelpers.php';

/*
| I17: the one Inventory panel of the Desk. An operator sees the register by
| status in their scope and the queues they can act on; an employee who only
| holds equipment sees a short summary; someone with no inventory right sees
| nothing. All of it comes from InventoryQueues, in a fixed number of queries.
*/

/**
 * The number printed under a data-test mark of the panel.
 */
function hubFigure(string $html, string $mark): ?int
{
    return preg_match('/data-test="'.preg_quote($mark, '/').'"[^>]*>\s*(\d+)\s*</', $html, $found) === 1 ? (int) $found[1] : null;
}

/**
 * The panel's HTML for a user.
 */
function hubPanelHtml(User $user): string
{
    return Livewire::actingAs($user)->test('inventory::desk.overview', ['card' => 'inventory-overview', 'size' => 'M'])->html();
}

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->away = City::factory()->create();
});

test('the module registers the panel and places it nowhere by default', function () {
    $registry = app(ModuleRegistry::class);
    $source = $registry->deskPanelSourceFor('inventory-overview');
    $operator = hubUser($this->city, ['inventory.view-city']);
    $holder = hubUser($this->city, ['inventory.view-own']);
    $nobody = hubUser($this->city, []);
    $panels = app(Panels::class);

    expect($source)->toBeInstanceOf(InventoryPanels::class)
        ->and($source->component('inventory-overview'))->toBe('inventory::desk.overview')
        ->and($source->routePanels())->toBe([])
        ->and($source->roleLayouts())->toBe([])
        ->and($panels->availableTo($operator))->toHaveKey('inventory-overview')
        ->and($panels->availableTo($holder))->toHaveKey('inventory-overview')
        ->and($panels->availableTo($nobody))->not->toHaveKey('inventory-overview')
        ->and($panels->availableTo($holder)['inventory-overview']['title'])->not->toStartWith('inventory.hub')
        ->and($panels->moduleComponentOf('inventory-overview'))->toBe('inventory::desk.overview')
        ->and(array_keys($panels->layoutFor($operator)))->not->toContain('inventory-overview');
});

test('an operator sees the register by status in their city and the queues they hold', function () {
    $operator = hubUser($this->city, ['inventory.view-city', 'inventory.transfer', 'inventory.approve-disposal', 'inventory.audit']);
    Asset::factory()->forCity($this->city)->inStock()->count(2)->create();
    Asset::factory()->forCity($this->city)->broken()->create();
    hubHold(hubEmployee($operator), $this->city, true);
    Asset::factory()->forCity($this->away)->inStock()->count(5)->create();
    hubInTransit($this->away, $this->city);
    hubInTransit($this->away, $this->city);
    hubPendingDisposal($this->city, hubUser($this->city, ['inventory.dispose']));
    Audit::factory()->open()->create(['city_id' => $this->city->id]);
    Audit::factory()->open()->create(['city_id' => $this->away->id]);

    $html = hubPanelHtml($operator);

    expect(hubFigure($html, 'inventory-status-in_stock'))->toBe(2)
        ->and(hubFigure($html, 'inventory-status-in_use'))->toBe(1)
        ->and(hubFigure($html, 'inventory-status-broken'))->toBe(2)
        ->and(hubFigure($html, 'inventory-status-missing'))->toBe(0)
        ->and(hubFigure($html, 'inventory-queue-transfers'))->toBe(2)
        ->and(hubFigure($html, 'inventory-queue-disposals'))->toBe(1)
        ->and(hubFigure($html, 'inventory-queue-audits'))->toBe(1)
        ->and($html)->toContain(route('inventory.transfers.index'), route('inventory.disposals.index'), route('inventory.audits.index'))
        ->and($html)->not->toContain('data-test="inventory-mine-pending"');
});

test('a queue is shown only to the person who holds its permission', function () {
    $operator = hubUser($this->city, ['inventory.view-city', 'inventory.transfer']);
    hubInTransit($this->away, $this->city);
    hubPendingDisposal($this->city, hubUser($this->city, ['inventory.dispose']));
    Audit::factory()->open()->create(['city_id' => $this->city->id]);

    $html = hubPanelHtml($operator);

    expect(hubFigure($html, 'inventory-queue-transfers'))->toBe(1)
        ->and($html)->not->toContain('inventory-queue-disposals')
        ->and($html)->not->toContain('inventory-queue-audits');
});

test('an operator who also holds equipment sees their unconfirmed handovers', function () {
    $operator = hubUser($this->city, ['inventory.view-city', 'inventory.view-own']);
    hubHold(hubEmployee($operator), $this->city, false);

    $html = hubPanelHtml($operator);

    expect(hubFigure($html, 'inventory-mine-pending'))->toBe(1)
        ->and($html)->toContain(route('inventory.mine'));
});

test('an employee who only holds equipment sees their own summary and a link to it', function () {
    $holder = hubUser($this->city, ['inventory.view-own']);
    hubHold(hubEmployee($holder), $this->city, false);
    hubHold(hubEmployee($holder), $this->city, true);
    Asset::factory()->forCity($this->city)->inStock()->count(3)->create();
    hubInTransit($this->away, $this->city);

    $html = hubPanelHtml($holder);

    expect(hubFigure($html, 'inventory-mine-held'))->toBe(2)
        ->and(hubFigure($html, 'inventory-mine-pending'))->toBe(1)
        ->and($html)->toContain(route('inventory.mine'))
        ->and($html)->not->toContain('inventory-status-')
        ->and($html)->not->toContain('inventory-queue-');
});

test('someone who lost the permission sees nothing', function () {
    $user = hubUser($this->city, []);
    hubHold(hubEmployee($user), $this->city, false);

    $html = hubPanelHtml($user);

    expect($html)->not->toContain('inventory-mine-')
        ->and($html)->not->toContain('inventory-status-')
        ->and($html)->not->toContain(route('inventory.mine'))
        ->and(app(InventoryPanels::class)->definitions()['inventory-overview']['allows']($user))->toBeFalse();
});

test('the number of queries does not grow with the number of assets', function () {
    $operator = hubUser($this->city, ['inventory.view-city', 'inventory.view-own', 'inventory.transfer', 'inventory.approve-disposal', 'inventory.audit']);
    Asset::factory()->forCity($this->city)->inStock()->count(2)->create();
    hubHold(hubEmployee($operator), $this->city, false);
    hubInTransit($this->away, $this->city);

    $measure = function () use ($operator): int {
        hubNextRequest();
        DB::flushQueryLog();
        DB::enableQueryLog();
        hubPanelHtml($operator);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $measure();
    $few = $measure();

    Asset::factory()->forCity($this->city)->inStock()->count(25)->create();
    Asset::factory()->forCity($this->city)->broken()->count(10)->create();
    foreach (range(1, 5) as $ignored) {
        hubHold(hubEmployee($operator), $this->city, false);
        hubInTransit($this->away, $this->city, 3);
        hubPendingDisposal($this->city, hubUser($this->city, ['inventory.dispose']));
    }

    expect($measure())->toBe($few);
});

test('InventoryQueues reads each queue once per request', function () {
    $operator = hubUser($this->city, ['inventory.view-city', 'inventory.view-own', 'inventory.transfer', 'inventory.approve-disposal', 'inventory.audit']);
    hubHold(hubEmployee($operator), $this->city, false);
    hubInTransit($this->away, $this->city);
    $queues = app(InventoryQueues::class);

    $first = [$queues->handovers($operator)->count(), $queues->incomingTransfers($operator)->count(), $queues->statusCounts($operator), $queues->counts($operator)];

    DB::flushQueryLog();
    DB::enableQueryLog();
    $second = [$queues->handovers($operator)->count(), $queues->incomingTransfers($operator)->count(), $queues->statusCounts($operator), $queues->counts($operator)];
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($second)->toBe($first)->and($queries)->toBe(0)->and(app(InventoryQueues::class))->toBe($queues);
});
