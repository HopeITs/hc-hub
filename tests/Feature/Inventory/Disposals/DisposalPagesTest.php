<?php

use App\Models\Activity;
use App\Models\Media;
use App\Models\Permission;
use App\Support\Desk\Destinations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\DisposalFiles;

/*
| The disposals page (I13 slice 2): who may open it, the city scope, that a
| forged disposal or asset id opens nothing, that the requester never gets the
| approve buttons and the price stays hidden without viewPrice, a flat query
| count, and the three writes through the page (request with a document,
| approve, reject). Names, tags and prices are invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function disposalPageUser(City $city, array $permissions): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * A pending request of $asset by $requester (no Action: a plain row).
 *
 * @param  array<string, mixed>  $state
 */
function disposalPageRow(Asset $asset, User $requester, array $state = []): Disposal
{
    return Activity::withoutRecording(fn (): Disposal => Disposal::factory()->create([
        'asset_id' => $asset->id,
        'requested_by' => $requester->id,
        ...$state,
    ]));
}

beforeEach(function () {
    Storage::fake('local');

    [$this->home, $this->away] = Activity::withoutRecording(fn (): array => [City::factory()->create(), City::factory()->create()]);

    $this->requester = disposalPageUser($this->home, ['inventory.view-city', 'inventory.dispose']);
    $this->approver = disposalPageUser($this->home, ['inventory.view-city', 'inventory.approve-disposal']);

    $this->asset = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->home)->broken()->create());
    $this->foreign = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->away)->broken()->create());
});

test('a guest is sent to sign in and a user with neither permission gets 403', function () {
    $this->get(route('inventory.disposals.index'))->assertRedirect();

    $nobody = disposalPageUser($this->home, ['inventory.view-city', 'inventory.manage']);

    $this->actingAs($nobody)->get(route('inventory.disposals.index'))->assertForbidden();
    Livewire::actingAs($nobody)->test('inventory::disposals.index')->assertForbidden();

    $this->actingAs($this->requester)->get(route('inventory.disposals.index'))->assertOk();
    $this->actingAs($this->approver)->get(route('inventory.disposals.index'))->assertOk();
});

test('the tabs list pending and decided requests of the viewer\'s cities only', function () {
    $pending = disposalPageRow($this->asset, $this->requester);
    $decidedAsset = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->home)->broken()->create());
    $decided = disposalPageRow($decidedAsset, $this->requester, ['status' => DisposalStatus::Rejected, 'pending_marker' => null, 'decided_by' => $this->approver->id, 'decided_at' => now(), 'decision_note' => 'Still usable']);
    $abroad = disposalPageRow($this->foreign, $this->requester);

    $page = Livewire::actingAs($this->approver)->test('inventory::disposals.index')->assertSet('tab', 'pending');

    expect($page->instance()->disposals->pluck('id')->all())->toBe([$pending->id]);

    $page->set('tab', 'decided');

    expect($page->instance()->disposals->pluck('id')->all())->toBe([$decided->id])
        ->and(Disposal::query()->visibleTo($this->approver)->pluck('id')->all())->not->toContain($abroad->id);

    $page->set('tab', 'nonsense')->assertSet('tab', 'pending');
});

test('a forged disposal id answers 404, a request of someone else\'s city too', function () {
    $abroad = disposalPageRow($this->foreign, $this->requester);

    foreach (['openReview', 'approve', 'reject'] as $method) {
        Livewire::actingAs($this->approver)->test('inventory::disposals.index')->call($method, 999999)->assertNotFound();
        Livewire::actingAs($this->approver)->test('inventory::disposals.index')->call($method, $abroad->id)->assertNotFound();
    }

    expect($abroad->fresh()->status)->toBe(DisposalStatus::Pending);
});

test('the requester sees no approve button and cannot decide through the page', function () {
    $own = disposalPageRow($this->asset, $this->requester);

    $page = Livewire::actingAs($this->requester)->test('inventory::disposals.index')
        ->call('openReview', $own->id)
        ->assertSet('showReviewModal', true)
        ->assertDontSeeHtml('data-test="approve-disposal"')
        ->assertDontSeeHtml('data-test="reject-disposal"');

    $page->call('approve', $own->id)->assertForbidden();
    Livewire::actingAs($this->requester)->test('inventory::disposals.index')->set('note', 'No')->call('reject', $own->id)->assertForbidden();

    expect($own->fresh()->status)->toBe(DisposalStatus::Pending);

    Livewire::actingAs($this->approver)->test('inventory::disposals.index')
        ->call('openReview', $own->id)
        ->assertSeeHtml('data-test="approve-disposal"')
        ->assertSeeHtml('data-test="reject-disposal"');
});

test('the price shows only to a viewer who passes viewPrice', function () {
    $sale = disposalPageRow($this->asset, $this->requester, ['type' => DisposalType::Sold, 'price' => '4321.50', 'currency' => 'EUR', 'buyer_name' => 'Sample Buyer']);

    Livewire::actingAs($this->requester)->test('inventory::disposals.index')
        ->assertDontSee('4,321.50')->assertDontSee('4321.50')
        ->call('openReview', $sale->id)
        ->assertDontSee('4,321.50')->assertDontSee('4321.50');

    Livewire::actingAs($this->approver)->test('inventory::disposals.index')
        ->assertSee('4,321.50')
        ->call('openReview', $sale->id)
        ->assertSee('Sample Buyer');
});

test('the index reads the same number of queries for 3 rows as for 15', function () {
    $countQueries = function (): int {
        Livewire::actingAs($this->approver)->test('inventory::disposals.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($this->approver)->test('inventory::disposals.index')->assertOk();

        return $queries;
    };

    $make = function (int $count): void {
        Activity::withoutRecording(function () use ($count): void {
            foreach (Asset::factory()->count($count)->forCity($this->home)->broken()->create() as $asset) {
                Disposal::factory()->sold()->create(['asset_id' => $asset->id, 'requested_by' => $this->requester->id]);
            }
        });
    };

    $make(3);
    $short = $countQueries();

    $make(12);
    $full = $countQueries();

    expect(Disposal::query()->count())->toBe(15)->and($full)->toBe($short);
});

test('a forged or out-of-scope ?request= asset opens nothing', function (string $target) {
    $id = match ($target) {
        'missing' => '999999',
        'foreign' => (string) $this->foreign->id,
        'nonsense' => 'abc',
        'no permission' => (string) $this->asset->id,
    };
    $user = $target === 'no permission' ? $this->approver : $this->requester;

    Livewire::withQueryParams(['request' => $id])->actingAs($user)->test('inventory::disposals.index')
        ->assertSet('showRequestModal', false)
        ->assertSet('requestAssetId', null)
        ->assertDontSee($this->foreign->asset_tag);
})->with(['missing', 'foreign', 'nonsense', 'no permission']);

test('a requestable ?request= asset opens the request modal', function () {
    Livewire::withQueryParams(['request' => (string) $this->asset->id])->actingAs($this->requester)->test('inventory::disposals.index')
        ->assertSet('showRequestModal', true)
        ->assertSet('requestAssetId', $this->asset->id)
        ->assertSee($this->asset->asset_tag);
});

test('a request through the page creates a pending disposal with a document', function () {
    $this->actingAs($this->requester);

    Livewire::withQueryParams(['request' => (string) $this->asset->id])->test('inventory::disposals.index')
        ->set('form.type', 'sold')
        ->set('form.reason', 'Replaced by a newer laptop')
        ->set('form.price', '150')
        ->set('form.currency', 'USD')
        ->set('form.buyer_kind', 'name')
        ->set('form.buyer_name', 'Sample Buyer')
        ->set('documents.0', validUpload('receipt.pdf'))
        ->call('submitRequest')
        ->assertHasNoErrors()
        ->assertSet('showRequestModal', false)
        ->assertSet('tab', 'pending');

    $disposal = Disposal::query()->sole();

    expect($disposal->status)->toBe(DisposalStatus::Pending)
        ->and($disposal->type)->toBe(DisposalType::Sold)
        ->and($disposal->requested_by)->toBe($this->requester->id)
        ->and($disposal->price)->toBe('150.00')
        ->and($disposal->buyer_name)->toBe('Sample Buyer')
        ->and($disposal->files()->count())->toBe(1)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('a request the register refuses shows as a field error, not a 500', function () {
    $this->actingAs($this->requester);
    disposalPageRow($this->asset, $this->requester);

    Livewire::withQueryParams(['request' => (string) $this->asset->id])->test('inventory::disposals.index')
        ->set('form.type', 'disposed')
        ->set('form.reason', 'Beyond repair')
        ->call('submitRequest')
        ->assertHasErrors(['request'])
        ->assertSet('showRequestModal', true);

    Livewire::withQueryParams(['request' => (string) $this->asset->id])->test('inventory::disposals.index')
        ->set('form.type', 'sold')
        ->set('form.reason', '')
        ->call('submitRequest')
        ->assertHasErrors(['form.reason']);

    expect(Disposal::query()->count())->toBe(1);
});

test('a file that is not a document is never stored', function () {
    $this->actingAs($this->requester);

    Livewire::withQueryParams(['request' => (string) $this->asset->id])->test('inventory::disposals.index')
        ->set('form.type', 'disposed')
        ->set('form.reason', 'Beyond repair')
        ->set('documents.0', UploadedFile::fake()->create('notes.txt', 10, 'text/plain'))
        ->call('submitRequest');

    expect(Media::query()->where('mediable_type', 'inventory_disposal')->count())->toBe(0);
});

test('an approver approves through the page and the asset leaves the register', function () {
    $disposal = disposalPageRow($this->asset, $this->requester);

    Livewire::actingAs($this->approver)->test('inventory::disposals.index')
        ->call('openReview', $disposal->id)
        ->assertSet('showReviewModal', true)
        ->set('note', 'Approved by committee')
        ->call('approve', $disposal->id)
        ->assertHasNoErrors()
        ->assertSet('showReviewModal', false);

    expect($disposal->fresh()->status)->toBe(DisposalStatus::Approved)
        ->and($disposal->fresh()->decided_by)->toBe($this->approver->id)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Disposed);
});

test('rejecting needs a note and leaves the asset untouched', function () {
    $disposal = disposalPageRow($this->asset, $this->requester);

    $page = Livewire::actingAs($this->approver)->test('inventory::disposals.index')
        ->call('openReview', $disposal->id)
        ->call('reject', $disposal->id)
        ->assertHasErrors(['note']);

    expect($disposal->fresh()->status)->toBe(DisposalStatus::Pending);

    $page->set('note', 'Still usable')->call('reject', $disposal->id)->assertHasNoErrors();

    expect($disposal->fresh()->status)->toBe(DisposalStatus::Rejected)
        ->and($disposal->fresh()->decision_note)->toBe('Still usable')
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('documents of a pending request can be added and removed, a decided one is read-only', function () {
    $disposal = disposalPageRow($this->asset, $this->requester);

    $page = Livewire::actingAs($this->requester)->test('inventory::disposals.index')
        ->call('openReview', $disposal->id)
        ->set('reviewUpload', validUpload('minutes.pdf'))
        ->call('attachDocument')
        ->assertHasNoErrors();

    $media = $disposal->files()->sole();

    $page->call('removeDocument', $media->id)->assertHasNoErrors();

    expect($disposal->files()->count())->toBe(0);

    Livewire::actingAs($this->approver)->test('inventory::disposals.index')
        ->call('openReview', $disposal->id)
        ->set('reviewUpload', validUpload('minutes.pdf'))
        ->call('attachDocument')
        ->assertForbidden();

    app(DisposalFiles::class)->attach($disposal, $this->requester, validUpload('receipt.pdf'));
    $file = $disposal->files()->sole();
    $disposal->forceFill(['status' => DisposalStatus::Approved, 'pending_marker' => null])->saveQuietly();

    $this->actingAs($this->approver)->get(route('inventory.disposals.files.download', [$disposal->id, $file->id]))->assertOk();
    $this->actingAs($disposal->requester)->get(route('inventory.disposals.files.download', [$disposal->id, $file->id]))->assertOk();
    $this->actingAs(disposalPageUser($this->away, ['inventory.view-city', 'inventory.approve-disposal']))
        ->get(route('inventory.disposals.files.download', [$disposal->id, $file->id]))->assertNotFound();

    Livewire::actingAs($this->requester)->test('inventory::disposals.index')
        ->call('openReview', $disposal->id)
        ->assertDontSeeHtml('data-test="remove-document"')
        ->call('removeDocument', $file->id);
});

test('the Desk offers the page to an approver and not to a user with neither permission', function () {
    $nobody = disposalPageUser($this->home, ['inventory.view-city']);

    expect(app(Destinations::class)->allows($this->approver, 'inventory.disposals.index'))->toBeTrue()
        ->and(app(Destinations::class)->allows($this->requester, 'inventory.disposals.index'))->toBeTrue()
        ->and(app(Destinations::class)->allows($nobody, 'inventory.disposals.index'))->toBeFalse()
        ->and(str_contains(json_encode(app(Destinations::class)->sidebarFor($this->approver)), 'inventory.disposals.index'))->toBeTrue()
        ->and(str_contains(json_encode(app(Destinations::class)->sidebarFor($nobody)), 'inventory.disposals.index'))->toBeFalse();
});

test('a ?request= asset on an open transfer opens nothing', function () {
    $stock = Activity::withoutRecording(function (): Asset {
        $stock = Asset::factory()->forCity($this->home)->inStock()->create();
        Transfer::factory()->draft()->holding([$stock])->create(['from_city_id' => $this->home->id, 'to_city_id' => $this->away->id]);

        return $stock;
    });

    Livewire::withQueryParams(['request' => (string) $stock->id])->actingAs($this->requester)->test('inventory::disposals.index')
        ->assertSet('showRequestModal', false)
        ->assertSet('requestAssetId', null);
});

test('the asset page offers the request in its danger menu only when the asset can leave and the viewer may ask', function () {
    [$sold, $moving] = Activity::withoutRecording(function (): array {
        $moving = Asset::factory()->forCity($this->home)->inStock()->create();
        Transfer::factory()->inTransit()->holding([$moving])->create(['from_city_id' => $this->home->id, 'to_city_id' => $this->away->id]);

        return [Asset::factory()->forCity($this->home)->create(['status' => AssetStatus::Sold]), $moving];
    });
    $reader = disposalPageUser($this->home, ['inventory.view-city']);

    Livewire::actingAs($this->requester)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSeeHtml('data-test="request-disposal"')
        ->assertSeeHtml(e(route('inventory.disposals.index', ['request' => $this->asset->id])));

    foreach ([[$this->requester, $sold], [$this->requester, $moving], [$reader, $this->asset], [$this->approver, $this->asset]] as [$user, $asset]) {
        Livewire::actingAs($user)->test('inventory::assets.show', ['asset' => $asset->id])->assertDontSeeHtml('data-test="request-disposal"');
    }
});

test('I19-m5: a document is read back only by the viewers of the price or the requester', function () {
    $disposal = disposalPageRow($this->asset, $this->requester);
    app(DisposalFiles::class)->attach($disposal, $this->requester, validUpload('receipt.pdf'));
    $file = $disposal->files()->sole();
    $url = route('inventory.disposals.files.download', [$disposal->id, $file->id]);

    $otherDisposer = disposalPageUser($this->home, ['inventory.view-city', 'inventory.dispose']);
    $manager = disposalPageUser($this->home, ['inventory.view-city', 'inventory.dispose', 'inventory.manage']);

    $this->actingAs($this->requester)->get($url)->assertOk();
    $this->actingAs($manager)->get($url)->assertOk();
    $this->actingAs($this->approver)->get($url)->assertOk();
    $this->actingAs($otherDisposer)->get($url)->assertForbidden();
});
