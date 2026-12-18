<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Notifications\SubjectLinks;
use App\Support\Desk\Destinations;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| "My equipment" (I08): the signed-in employee's own items, confirm receipt in
| one click, report a problem. The employee comes from the signed-in user on
| the server; every id the browser sends is looked up through that employee's
| own rows. The notification for an asset leads here for its holder.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function myEquipmentUser(City $city, array $permissions, ?Employee $employee = null, bool $withEmployee = true): User
{
    return Activity::withoutRecording(function () use ($city, $permissions, $employee, $withEmployee): User {
        $employee ??= $withEmployee ? Employee::factory()->create(['city_id' => $city->id]) : null;
        $user = User::factory()->create(['employee_id' => $employee?->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * Hand a new asset of $city to $employee through the Action, as IT, without logging the fixture.
 *
 * @param  array<string, mixed>  $attributes
 */
function myEquipmentHandOver(Employee $employee, City $city, array $attributes = [], bool $acknowledged = false): Custody
{
    $it = test()->it;

    return Activity::withoutRecording(function () use ($employee, $city, $attributes, $acknowledged, $it): Custody {
        $asset = Asset::factory()->forCity($city)->inStock()->create($attributes);

        test()->actingAs($it);
        $custody = app(AssignAsset::class)->handle($asset, HolderType::Employee, $employee->id, AssetCondition::Good);

        if ($acknowledged) {
            $holderUser = User::query()->where('employee_id', $employee->id)->firstOrFail();
            test()->actingAs($holderUser);
            $custody = app(AcknowledgeCustody::class)->handle($custody);
            test()->actingAs($it);
        }

        return $custody;
    });
}

function myEquipmentPage(?User $user): mixed
{
    return Livewire::actingAs($user)->test('inventory::mine.index');
}

/**
 * Where $needle first appears in $html, to prove a section order.
 */
function myEquipmentPosition(string $html, string $needle): int
{
    $position = strpos($html, $needle);

    expect($position)->not->toBeFalse("[$needle] is not on the page");

    return (int) $position;
}

beforeEach(function () {
    $this->city = Activity::withoutRecording(fn () => City::factory()->create());
    $this->it = myEquipmentUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->me = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'first_name_en' => 'Lina', 'last_name_en' => 'Mansour']));
    $this->other = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'first_name_en' => 'Omar', 'last_name_en' => 'Khoury']));
    $this->user = myEquipmentUser($this->city, ['inventory.view-own'], $this->me);
    $this->otherUser = myEquipmentUser($this->city, ['inventory.view-own'], $this->other);
});

test('the page lists only my items: waiting first, then in my custody, then the returned history', function () {
    myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-PENDING-1']);
    myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-HELD-1'], acknowledged: true);
    myEquipmentHandOver($this->other, $this->city, ['asset_tag' => 'OTHERS-ASSET-1']);

    $returned = myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-RETURNED-1'], acknowledged: true);
    Activity::withoutRecording(function () use ($returned): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($returned, AssetCondition::Fair);
    });

    $page = myEquipmentPage($this->user)
        ->assertOk()
        ->assertSee('MINE-PENDING-1')
        ->assertSee('MINE-HELD-1')
        ->assertSee('MINE-RETURNED-1')
        ->assertDontSee('OTHERS-ASSET-1')
        ->assertSeeHtml('data-test="mine-pending"')
        ->assertSeeHtml('data-test="mine-held"')
        ->assertSeeHtml('data-test="mine-returned"')
        ->assertDontSeeHtml('data-test="mine-empty"')
        ->assertDontSeeHtml('data-test="mine-no-employee"');

    $html = $page->html();
    $pending = myEquipmentPosition($html, 'data-test="mine-pending"');
    $held = myEquipmentPosition($html, 'data-test="mine-held"');
    $history = myEquipmentPosition($html, 'data-test="mine-returned"');

    expect($pending)->toBeLessThan($held)->and($held)->toBeLessThan($history)
        ->and(myEquipmentPosition($html, 'MINE-PENDING-1'))->toBeBetween($pending, $held)
        ->and(myEquipmentPosition($html, 'MINE-HELD-1'))->toBeBetween($held, $history)
        ->and(myEquipmentPosition($html, 'MINE-RETURNED-1'))->toBeGreaterThan($history);

    // Only the unconfirmed one offers a button.
    expect(substr_count($html, 'data-test="confirm-receipt"'))->toBe(1);
});

test('a broken asset I still hold, and an imported one with no custody row, stay in my custody', function () {
    $custody = myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-BROKEN-1'], acknowledged: true);
    Activity::withoutRecording(fn () => $custody->asset->forceFill(['status' => AssetStatus::Broken])->save());

    Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inUse($this->me)->create(['asset_tag' => 'MINE-IMPORTED-1']));

    $html = myEquipmentPage($this->user)
        ->assertSee('MINE-BROKEN-1')
        ->assertSee('MINE-IMPORTED-1')
        ->html();

    expect(myEquipmentPosition($html, 'MINE-IMPORTED-1'))->toBeGreaterThan(myEquipmentPosition($html, 'data-test="mine-held"'))
        ->and(substr_count($html, 'data-test="confirm-receipt"'))->toBe(0);
});

test('the price, the invoice number and other people are never shown', function () {
    myEquipmentHandOver($this->me, $this->city, [
        'asset_tag' => 'MINE-SECRET-1',
        'purchase_price' => '4321.55',
        'currency' => 'USD',
        'invoice_number' => 'INV-HIDDEN-7788',
    ]);
    myEquipmentHandOver($this->other, $this->city, ['asset_tag' => 'OTHERS-ASSET-2']);

    myEquipmentPage($this->user)
        ->assertSee('MINE-SECRET-1')
        ->assertDontSee('4321.55')
        ->assertDontSee('INV-HIDDEN-7788')
        ->assertDontSee('Omar')
        ->assertDontSee('Khoury')
        ->assertDontSee($this->it->name);
});

test('confirming receipt sets the moment once and a second click writes nothing', function () {
    $custody = myEquipmentHandOver($this->me, $this->city);

    $page = myEquipmentPage($this->user)->call('confirmReceipt', $custody->id)->assertHasNoErrors();

    $confirmed = $custody->fresh();
    expect($confirmed->acknowledged_at)->not->toBeNull()
        ->and($confirmed->acknowledged_by)->toBe($this->user->id);

    $page->call('confirmReceipt', $custody->id)->assertHasNoErrors();

    expect($custody->fresh()->acknowledged_at->equalTo($confirmed->acknowledged_at))->toBeTrue()
        ->and(Activity::query()->where('event', 'inventory_asset.custody_acknowledged')->count())->toBe(1);

    $page->assertDontSeeHtml('data-test="confirm-receipt"');
});

test('a custody of another employee, a center or a department cannot be confirmed', function () {
    $theirs = myEquipmentHandOver($this->other, $this->city);
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->city->id]));
    $centerCustody = Activity::withoutRecording(function () use ($center): Custody {
        $this->actingAs($this->it);

        return app(AssignAsset::class)->handle(Asset::factory()->forCity($this->city)->inStock()->create(), HolderType::Center, $center->id, AssetCondition::Good);
    });

    foreach ([$theirs->id, $centerCustody->id, 987654] as $id) {
        myEquipmentPage($this->user)->call('confirmReceipt', $id)->assertNotFound();
    }

    expect(Custody::query()->whereNotNull('acknowledged_at')->count())->toBe(0)
        ->and(Activity::query()->where('event', 'inventory_asset.custody_acknowledged')->count())->toBe(0);
});

test('a hand-over that was closed meanwhile is shown as a refusal, not an error page', function () {
    $custody = myEquipmentHandOver($this->me, $this->city);
    $page = myEquipmentPage($this->user);

    Activity::withoutRecording(function () use ($custody): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($custody, AssetCondition::Good);
    });
    $this->actingAs($this->user);

    $page->call('confirmReceipt', $custody->id)->assertOk();

    expect($custody->fresh()->acknowledged_at)->toBeNull();
});

test('reporting a problem changes the status, keeps the custody open and logs the note', function (string $target, AssetStatus $status) {
    $custody = myEquipmentHandOver($this->me, $this->city, [], acknowledged: true);

    myEquipmentPage($this->user)
        ->call('openReport', $custody->asset_id)
        ->assertSet('showReportModal', true)
        ->set('reportForm.target', $target)
        ->set('reportForm.note', 'Screen is cracked')
        ->call('reportProblem')
        ->assertHasNoErrors()
        ->assertSet('showReportModal', false);

    $asset = $custody->asset->fresh();
    expect($asset->status)->toBe($status)
        ->and($custody->fresh()->isOpen())->toBeTrue()
        ->and($asset->employee_id)->toBe($this->me->id);

    $activity = Activity::query()->where('event', 'inventory_asset.condition_reported')->sole();
    expect($activity->properties['note'])->toBe('Screen is cracked');
})->with([
    'broken' => ['broken', AssetStatus::Broken],
    'missing' => ['missing', AssetStatus::Missing],
]);

test('the report button shows only while a problem can still be reported on the asset', function () {
    $custody = myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-REPORT-1'], acknowledged: true);

    myEquipmentPage($this->user)->assertSeeHtml('data-test="report-problem"');

    Activity::withoutRecording(fn () => $custody->asset->forceFill(['status' => AssetStatus::Missing])->save());

    myEquipmentPage($this->user)->assertSee('MINE-REPORT-1')->assertDontSeeHtml('data-test="report-problem"');
});

test('a forged asset id cannot be reported, and nothing is written', function () {
    $theirs = myEquipmentHandOver($this->other, $this->city);
    $stock = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());

    foreach ([$theirs->asset_id, $stock->id, 987654] as $id) {
        myEquipmentPage($this->user)->call('openReport', $id)->assertNotFound();
    }

    myEquipmentPage($this->user)->call('reportProblem')->assertNotFound();

    expect($theirs->asset->fresh()->status)->toBe(AssetStatus::InUse)
        ->and($stock->fresh()->status)->toBe(AssetStatus::InStock)
        ->and(Activity::query()->where('event', 'inventory_asset.condition_reported')->count())->toBe(0);
});

test('the chosen asset of the report dialog cannot be changed from the browser', function () {
    $mine = myEquipmentHandOver($this->me, $this->city);
    $theirs = myEquipmentHandOver($this->other, $this->city);

    expect(fn () => myEquipmentPage($this->user)
        ->call('openReport', $mine->asset_id)
        ->set('reportAssetId', $theirs->asset_id))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('only broken and missing can be reported, anything else is refused', function (string $target) {
    $custody = myEquipmentHandOver($this->me, $this->city, [], acknowledged: true);

    myEquipmentPage($this->user)
        ->call('openReport', $custody->asset_id)
        ->set('reportForm.target', $target)
        ->call('reportProblem')
        ->assertHasErrors('reportForm.target');

    expect($custody->asset->fresh()->status)->toBe(AssetStatus::InUse)
        ->and(Activity::query()->where('event', 'inventory_asset.condition_reported')->count())->toBe(0);
})->with(['in stock' => ['in_stock'], 'disposed' => ['disposed'], 'junk' => ['nonsense'], 'empty' => ['']]);

test('a user with no employee sees an empty state, and both methods answer 404', function () {
    $nobody = myEquipmentUser($this->city, ['inventory.view-own'], withEmployee: false);
    $custody = myEquipmentHandOver($this->me, $this->city, ['asset_tag' => 'MINE-PENDING-2']);

    myEquipmentPage($nobody)
        ->assertOk()
        ->assertSeeHtml('data-test="mine-no-employee"')
        ->assertDontSeeHtml('data-test="mine-pending"')
        ->assertDontSee('MINE-PENDING-2');

    myEquipmentPage($nobody)->call('confirmReceipt', $custody->id)->assertNotFound();
    myEquipmentPage($nobody)->call('openReport', $custody->asset_id)->assertNotFound();
    myEquipmentPage($nobody)->call('reportProblem')->assertNotFound();
});

test('an employee with nothing in their name sees an empty sentence', function () {
    myEquipmentPage($this->user)
        ->assertOk()
        ->assertSeeHtml('data-test="mine-empty"')
        ->assertDontSeeHtml('data-test="mine-no-employee"');
});

test('the route needs inventory.view-own', function () {
    $this->get(route('inventory.mine'))->assertRedirect();

    $without = myEquipmentUser($this->city, []);
    $this->actingAs($without)->get(route('inventory.mine'))->assertForbidden();

    $this->actingAs($this->user)->get(route('inventory.mine'))->assertOk();
});

test('the page reads the same number of queries for two items and for eight', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        myEquipmentPage($this->user);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        myEquipmentPage($this->user)->assertOk();

        return $queries;
    };

    myEquipmentHandOver($this->me, $this->city);
    $returned = myEquipmentHandOver($this->me, $this->city, [], acknowledged: true);
    Activity::withoutRecording(function () use ($returned): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($returned, AssetCondition::Good);
    });
    $two = $countQueries();

    foreach (range(1, 3) as $ignored) {
        myEquipmentHandOver($this->me, $this->city);
        myEquipmentHandOver($this->me, $this->city, [], acknowledged: true);
    }
    $returnedMore = myEquipmentHandOver($this->me, $this->city, [], acknowledged: true);
    Activity::withoutRecording(function () use ($returnedMore): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($returnedMore, AssetCondition::Good);
    });

    expect($this->me->inventoryCustodies()->count())->toBe(9)
        ->and($countQueries())->toBe($two);
});

test('the sidebar offers My equipment to a view-own user and to nobody without it', function () {
    $destinations = app(Destinations::class);

    expect($destinations->allows($this->user, 'inventory.mine'))->toBeTrue()
        ->and($destinations->allows(myEquipmentUser($this->city, []), 'inventory.mine'))->toBeFalse()
        ->and(collect($destinations->for($this->user))->pluck('route')->all())->toContain('inventory.mine');
});

test('a notification about an asset leads its holder to My equipment, and a reader of the register to the asset', function () {
    $custody = myEquipmentHandOver($this->me, $this->city);
    $id = $custody->asset_id;
    $links = app(SubjectLinks::class);

    $this->actingAs($this->user);
    expect($links->urlForSubject('inventory_asset', $id))->toBe(route('inventory.mine'));

    $this->actingAs($this->it);
    expect($links->urlForSubject('inventory_asset', $id))->toBe(route('inventory.assets.show', $id));

    auth()->logout();
    expect($links->urlForSubject('inventory_asset', $id))->toBe(route('inventory.mine'))
        ->and($links->urlForSubject('inventory_asset', 987654))->toBeNull();
});

test('a reader who may not open the asset page is never sent to it', function () {
    $custody = myEquipmentHandOver($this->me, $this->city);
    $id = $custody->asset_id;
    $links = app(SubjectLinks::class);

    // Another employee, who sees only their own items.
    $this->actingAs($this->otherUser);
    expect($links->urlForSubject('inventory_asset', $id))->toBe(route('inventory.mine'));

    // The former holder, opening the old notification after handing the item back.
    Activity::withoutRecording(function () use ($custody): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($custody, AssetCondition::Good);
    });

    $this->actingAs($this->user);
    expect($links->urlForSubject('inventory_asset', $id))->toBe(route('inventory.mine'));

    $this->get(route('inventory.assets.show', $id))->assertNotFound();
});
