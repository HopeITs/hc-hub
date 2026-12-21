<?php

use App\Models\Activity;
use Database\Factories\Inventory\CategoryFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Support\Desk\InventoryOverview;

require_once __DIR__.'/../Hub/HubHelpers.php';

/*
| I18: the inventory overview. Everything is read through Asset::visibleTo, the
| tiles and both breakdowns come from grouped queries, every number links to
| the register already filtered, the licence and SIM queues need their own
| permission, a holder who only has view-own is sent to My equipment, and a
| price or a licence key never reaches the page.
*/

/**
 * Permissions of an operator who may see every queue.
 */
const OVERVIEW_OPERATOR = [
    'inventory.view-own', 'inventory.view-city', 'inventory.manage', 'inventory.assign', 'inventory.transfer', 'inventory.dispose',
    'inventory.approve-disposal', 'inventory.sims.manage', 'inventory.licenses.manage',
];

/**
 * Assets of $city with the given status counts, in a category of $group.
 *
 * @param  array<string, int>  $counts  status => how many
 */
function overviewAssets(City $city, array $counts, CategoryGroup $group = CategoryGroup::It): void
{
    Activity::withoutRecording(function () use ($city, $counts, $group): void {
        $category = CategoryFactory::new()->create(['group' => $group]);

        foreach ($counts as $status => $number) {
            $state = match ($status) {
                'in_use' => 'inUse',
                'in_stock' => 'inStock',
                'broken' => 'broken',
                'missing' => 'missing',
                'sold' => 'sold',
            };

            Asset::factory()->forCity($city)->{$state}()->count($number)->create(['category_id' => $category->id]);
        }
    });
}

/**
 * The overview figures a user reads.
 *
 * @return array<string, mixed>
 */
function overviewFor(User $user): array
{
    app()->forgetScopedInstances();

    return app(InventoryOverview::class)->for($user);
}

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->other = City::factory()->create();
    $this->operator = hubUser($this->city, OVERVIEW_OPERATOR);
});

test('a holder who only has view-own is sent to My equipment', function () {
    $holder = hubUser($this->city, ['inventory.view-own']);

    $this->actingAs($holder)->get(route('inventory.overview'))->assertRedirect(route('inventory.mine'));
});

test('an operator opens the overview', function () {
    $this->actingAs($this->operator)->get(route('inventory.overview'))->assertOk();
});

test('the tiles count only what the viewer may see, and not retired assets', function () {
    overviewAssets($this->city, ['in_use' => 3, 'in_stock' => 2, 'broken' => 1, 'missing' => 1, 'sold' => 4]);
    overviewAssets($this->other, ['in_use' => 5, 'in_stock' => 5]);

    $figures = overviewFor($this->operator);

    expect($figures['statuses'])->toBe(['in_use' => 3, 'in_stock' => 2, 'broken' => 1, 'missing' => 1]);
});

test('the city table lists only cities in scope, and every number links to the filtered register', function () {
    overviewAssets($this->city, ['in_use' => 2, 'broken' => 1]);
    overviewAssets($this->other, ['in_use' => 7]);

    $mine = overviewFor($this->operator)['cities'];

    expect(array_column($mine, 'id'))->toBe([$this->city->id])
        ->and($mine[0]['counts'])->toBe(['in_use' => 2, 'in_stock' => 0, 'broken' => 1, 'missing' => 0])
        ->and($mine[0]['total'])->toBe(3);

    $everywhere = hubUser($this->city, ['inventory.view-all']);

    expect(collect(overviewFor($everywhere)['cities'])->pluck('total', 'id')->sortKeys()->all())->toBe([$this->city->id => 3, $this->other->id => 7]);

    $html = Livewire::actingAs($everywhere)->test('inventory::overview.index')->html();

    expect($html)->toContain(e(route('inventory.assets.index', ['status' => 'in_use', 'city' => $this->other->id])))
        ->toContain(e(route('inventory.assets.index', ['city' => $this->city->id])));
});

test('the category group table counts by group and links to the group filter', function () {
    overviewAssets($this->city, ['in_use' => 2, 'in_stock' => 1], CategoryGroup::It);
    overviewAssets($this->city, ['missing' => 3], CategoryGroup::Network);

    $groups = collect(overviewFor($this->operator)['groups'])->keyBy('group');

    expect($groups['it']['counts']['in_use'])->toBe(2)
        ->and($groups['it']['total'])->toBe(3)
        ->and($groups['network']['counts']['missing'])->toBe(3)
        ->and($groups)->not->toHaveKey('media');

    $html = Livewire::actingAs($this->operator)->test('inventory::overview.index')->html();

    expect($html)->toContain(e(route('inventory.assets.index', ['group' => 'network', 'status' => 'missing'])));
});

test('the queues count in the viewer\'s scope and link to the filtered registers', function () {
    $someone = Employee::factory()->create(['city_id' => $this->city->id]);
    $foreigner = Employee::factory()->create(['city_id' => $this->other->id]);

    hubHold($someone, $this->city);                               // waiting, in scope, not the viewer's own
    hubHold(Employee::factory()->create(['city_id' => $this->city->id]), $this->city);
    hubHold(Employee::factory()->create(['city_id' => $this->city->id]), $this->city, acknowledged: true);
    hubHold($foreigner, $this->other);                            // outside the scope
    hubInTransit($this->other, $this->city, 2);                   // incoming here
    hubInTransit($this->city, $this->other);                      // outgoing: not an incoming one
    hubPendingDisposal($this->city, hubUser($this->city, ['inventory.dispose']));
    hubPendingDisposal($this->other, hubUser($this->other, ['inventory.dispose']));
    Activity::withoutRecording(function (): void {
        License::factory()->forCity($this->city)->expiringIn(10)->create();
        License::factory()->forCity($this->city)->expiringIn(31)->create();
        License::factory()->forCity($this->other)->expiringIn(5)->create();
        SimLine::factory()->forCity($this->city)->status(SimStatus::Suspended)->create();
        SimLine::factory()->forCity($this->city)->status(SimStatus::Active)->create();
        SimLine::factory()->forCity($this->other)->status(SimStatus::Suspended)->create();
    });

    $queues = overviewFor($this->operator)['queues'];

    expect($queues)->toBe(['handovers' => 2, 'transfers' => 1, 'disposals' => 1, 'licenses' => 1, 'sims' => 1]);

    $html = Livewire::actingAs($this->operator)->test('inventory::overview.index')->html();

    expect($html)->toContain(e(route('inventory.assets.index', ['unconfirmed' => 1])))
        ->toContain(e(route('inventory.transfers.index', ['tab' => 'incoming'])))
        ->toContain(e(route('inventory.disposals.index', ['tab' => 'pending'])))
        ->toContain(e(route('inventory.licenses.index', ['expiry' => 'soon'])))
        ->toContain(e(route('inventory.sims.index', ['status' => 'suspended'])));
});

test('the licence and SIM queues need their own permission', function () {
    $plain = hubUser($this->city, ['inventory.view-city']);
    Activity::withoutRecording(function (): void {
        License::factory()->forCity($this->city)->expiringIn(10)->create();
        SimLine::factory()->forCity($this->city)->status(SimStatus::Suspended)->create();
    });

    $queues = overviewFor($plain)['queues'];
    $html = Livewire::actingAs($plain)->test('inventory::overview.index')->html();

    expect($queues)->toBe(['handovers' => 0, 'transfers' => null, 'disposals' => null, 'licenses' => null, 'sims' => null])
        ->and($html)->not->toContain(route('inventory.licenses.index'))
        ->not->toContain(route('inventory.sims.index'))
        ->not->toContain(route('inventory.transfers.index'));
});

test('no price and no licence key reach the page', function () {
    Activity::withoutRecording(function (): void {
        Asset::factory()->forCity($this->city)->broken()->create(['purchase_price' => '98765.43', 'currency' => 'USD']);
        License::factory()->forCity($this->city)->expiringIn(10)->create(['license_key' => 'SECRET-KEY-4242']);
    });

    $html = Livewire::actingAs($this->operator)->test('inventory::overview.index')->html();

    expect($html)->not->toContain('98765')->not->toContain('SECRET-KEY-4242');
});

test('the page renders in Arabic with every label translated', function () {
    $operator = hubUser($this->city, OVERVIEW_OPERATOR, locale: 'ar');
    overviewAssets($this->city, ['in_use' => 1]);
    app()->setLocale('ar');

    $html = Livewire::actingAs($operator)->test('inventory::overview.index')->html();

    expect($html)->not->toContain('inventory.overview.')->not->toContain('inventory.hub.');
});

test('the number of queries does not grow with cities and assets', function () {
    $viewer = hubUser($this->city, [...OVERVIEW_OPERATOR, 'inventory.view-all']);
    overviewAssets($this->city, ['in_use' => 1]);
    overviewFor($viewer);                                         // warm the permission cache

    $measure = function () use ($viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($viewer)->test('inventory::overview.index');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $small = $measure();

    foreach (City::factory()->count(4)->create() as $city) {
        overviewAssets($city, ['in_use' => 3, 'in_stock' => 2, 'broken' => 1, 'missing' => 1], CategoryGroup::Network);
        hubHold(Employee::factory()->create(['city_id' => $city->id]), $city);
        hubInTransit($city, $this->city);
    }

    expect($measure())->toBe($small);
});

test('the asset register can be narrowed to unconfirmed hand-overs', function () {
    $waiting = hubHold(Employee::factory()->create(['city_id' => $this->city->id]), $this->city);
    $confirmed = hubHold(Employee::factory()->create(['city_id' => $this->city->id]), $this->city, acknowledged: true);
    $stock = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->inStock()->create());

    $component = Livewire::actingAs($this->operator)->withQueryParams(['unconfirmed' => '1'])->test('inventory::assets.index');

    $component->assertSee($waiting->asset_tag)->assertDontSee($confirmed->asset_tag)->assertDontSee($stock->asset_tag);
    expect(Custody::query()->open()->whereNull('acknowledged_at')->where('asset_id', $waiting->id)->exists())->toBeTrue();
});
