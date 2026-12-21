<?php

use App\Notifications\SubjectLinks;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\City;
use Modules\Hr\Support\Inbox\HrSubjectLinks;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\Inbox\InventorySubjectLinks;

require_once __DIR__.'/HubHelpers.php';

/*
| I17: where each of the module's records leads from a notification or an
| activity row. A signed-in reader gets the page only when they may open it;
| with nobody signed in (a queued e-mail or push) the record's page is
| returned, because recipients are chosen by permission.
*/

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->away = City::factory()->create();
    $this->links = app(SubjectLinks::class);
});

test('the module answers for its own morph types and leaves employee and center to others', function () {
    $registry = app(ModuleRegistry::class);

    foreach (['inventory_asset', 'inventory_transfer', 'inventory_audit', 'inventory_disposal', 'inventory_sim_line', 'inventory_sim_plan', 'inventory_license'] as $type) {
        expect($registry->subjectLinkSourceFor($type))->toBeInstanceOf(InventorySubjectLinks::class);
    }

    expect($registry->subjectLinkSourceFor('employee'))->toBeInstanceOf(HrSubjectLinks::class)
        ->and(app(InventorySubjectLinks::class)->handles('employee'))->toBeFalse()
        ->and(app(InventorySubjectLinks::class)->handles('center'))->toBeFalse();
});

test('an asset keeps its rule: holder to My equipment, a reader who may open it to the asset, others to My equipment', function () {
    $holder = hubUser($this->city, ['inventory.view-own']);
    $held = hubHold(hubEmployee($holder), $this->city, true);
    $stock = Asset::factory()->forCity($this->city)->inStock()->create();
    $operator = hubUser($this->city, ['inventory.view-city']);
    $stranger = hubUser($this->away, ['inventory.view-city']);

    $this->actingAs($holder);
    expect($this->links->routeFor('inventory_asset', $held->id))->toBe(route('inventory.mine'));

    $this->actingAs($operator);
    expect($this->links->routeFor('inventory_asset', $stock->id))->toBe(route('inventory.assets.show', $stock->id));

    $this->actingAs($stranger);
    expect($this->links->routeFor('inventory_asset', $stock->id))->toBe(route('inventory.mine'))
        ->and($this->links->routeFor('inventory_asset', 9999999))->toBeNull();

    Auth::logout();
    expect($this->links->routeFor('inventory_asset', $stock->id))->toBe(route('inventory.mine'));
});

test('a transfer leads to its page for a user of either city, and to nobody else', function () {
    $transfer = hubInTransit($this->away, $this->city);
    $destination = hubUser($this->city, ['inventory.transfer']);
    $source = hubUser($this->away, ['inventory.transfer']);
    $outsider = hubUser(City::factory()->create(), ['inventory.transfer']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $page = route('inventory.transfers.show', $transfer);

    foreach ([[$destination, $page], [$source, $page], [$outsider, null], [$plain, null]] as [$reader, $expected]) {
        $this->actingAs($reader);
        expect($this->links->routeFor('inventory_transfer', $transfer->id))->toBe($expected);
    }

    expect($this->links->routeFor('inventory_transfer', 9999999))->toBeNull();

    Auth::logout();
    expect($this->links->routeFor('inventory_transfer', $transfer->id))->toBe($page);
});

test('an audit leads to its page for the people who audit its city', function () {
    $audit = Audit::factory()->open()->create(['city_id' => $this->city->id]);
    $auditor = hubUser($this->city, ['inventory.audit']);
    $faraway = hubUser($this->away, ['inventory.audit']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $page = route('inventory.audits.show', $audit);

    foreach ([[$auditor, $page], [$faraway, null], [$plain, null]] as [$reader, $expected]) {
        $this->actingAs($reader);
        expect($this->links->routeFor('inventory_audit', $audit->id))->toBe($expected);
    }

    Auth::logout();
    expect($this->links->routeFor('inventory_audit', $audit->id))->toBe($page)
        ->and($this->links->routeFor('inventory_audit', 9999999))->toBeNull();
});

test('a disposal leads to the disposals page for who requests or approves in its city', function () {
    $requester = hubUser($this->city, ['inventory.dispose']);
    $disposal = hubPendingDisposal($this->city, $requester);
    $approver = hubUser($this->city, ['inventory.approve-disposal']);
    $faraway = hubUser($this->away, ['inventory.approve-disposal']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $page = route('inventory.disposals.index');

    foreach ([[$requester, $page], [$approver, $page], [$faraway, null], [$plain, null]] as [$reader, $expected]) {
        $this->actingAs($reader);
        expect($this->links->routeFor('inventory_disposal', $disposal->id))->toBe($expected);
    }

    Auth::logout();
    expect($this->links->routeFor('inventory_disposal', $disposal->id))->toBe($page)
        ->and($this->links->routeFor('inventory_disposal', 9999999))->toBeNull();
});

test('a SIM line and a SIM plan lead to the SIM page for the people who manage lines', function () {
    $line = SimLine::factory()->forCity($this->city)->create();
    $plan = SimPlan::factory()->create();
    $manager = hubUser($this->city, ['inventory.sims.manage']);
    $faraway = hubUser($this->away, ['inventory.sims.manage']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $page = route('inventory.sims.index');

    foreach ([[$manager, $page, $page], [$faraway, null, $page], [$plain, null, null]] as [$reader, $forLine, $forPlan]) {
        $this->actingAs($reader);
        expect($this->links->routeFor('inventory_sim_line', $line->id))->toBe($forLine)
            ->and($this->links->routeFor('inventory_sim_plan', $plan->id))->toBe($forPlan);
    }

    Auth::logout();
    expect($this->links->routeFor('inventory_sim_line', $line->id))->toBe($page)
        ->and($this->links->routeFor('inventory_sim_plan', $plan->id))->toBe($page)
        ->and($this->links->routeFor('inventory_sim_line', 9999999))->toBeNull()
        ->and($this->links->routeFor('inventory_sim_plan', 9999999))->toBeNull();
});

test('a licence leads to the licences page for the people who manage them in its city', function () {
    $license = License::factory()->forCity($this->city)->create();
    $manager = hubUser($this->city, ['inventory.licenses.manage']);
    $faraway = hubUser($this->away, ['inventory.licenses.manage']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $page = route('inventory.licenses.index');

    foreach ([[$manager, $page], [$faraway, null], [$plain, null]] as [$reader, $expected]) {
        $this->actingAs($reader);
        expect($this->links->routeFor('inventory_license', $license->id))->toBe($expected);
    }

    Auth::logout();
    expect($this->links->routeFor('inventory_license', $license->id))->toBe($page)
        ->and($this->links->routeFor('inventory_license', 9999999))->toBeNull()
        ->and(json_encode([$page]))->not->toContain($license->license_key);
});
