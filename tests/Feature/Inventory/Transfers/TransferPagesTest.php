<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\TransferItem;
use Modules\Inventory\Support\Desk\InventoryDestinations;

/*
| The transfer pages (I12 slice 2): who may open them, that the city scope
| holds (a forged transfer id is a 404, a forged, out-of-scope or mixed-city
| `?add=` id opens nothing and leaks nothing), the three tabs, the "Add to
| transfer" modal, the source side's send / cancel / remove and the
| destination's receive / close, a flat number of queries on the index, and
| the asset register's badge, checkboxes and the show page's menu entry.
| Cities, tags and notes are invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function transferPageUser(City $city, array $permissions = ['inventory.view-city', 'inventory.transfer']): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $employee = Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * A transfer from the source to the destination holding $assets, built by the factory.
 *
 * @param  list<Asset>  $assets
 */
function transferPageMake(object $test, string $state, array $assets, array $attributes = []): Transfer
{
    return Activity::withoutRecording(fn () => Transfer::factory()->{$state}()->holding($assets)
        ->create(['from_city_id' => $test->source->id, 'to_city_id' => $test->dest->id, ...$attributes]));
}

/** The references the index lists on $tab for $user. */
function transferPageRefs(User $user, string $tab): array
{
    $refs = Livewire::actingAs($user)->withQueryParams(['tab' => $tab])->test('inventory::transfers.index')->instance()->transfers->pluck('reference')->all();
    sort($refs);

    return $refs;
}

beforeEach(function () {
    [$this->source, $this->dest, $this->third, $this->assets, $this->foreign] = Activity::withoutRecording(function (): array {
        $source = City::factory()->create();
        $third = City::factory()->create();

        return [$source, City::factory()->create(), $third, Asset::factory()->forCity($source)->count(3)->create(), Asset::factory()->forCity($third)->create()];
    });

    $this->sender = transferPageUser($this->source);
    $this->receiver = transferPageUser($this->dest);
    $this->outsider = transferPageUser($this->third);
    $this->ids = $this->assets->pluck('id')->all();
});

test('a guest is sent to the sign-in page', function () {
    $transfer = transferPageMake($this, 'draft', [$this->assets[0]]);

    $this->get(route('inventory.transfers.index'))->assertRedirect(route('login'));
    $this->get(route('inventory.transfers.show', $transfer->id))->assertRedirect(route('login'));
});

test('without inventory.transfer both pages answer 403', function () {
    $viewer = transferPageUser($this->source, ['inventory.view-city']);
    $transfer = transferPageMake($this, 'draft', [$this->assets[0]]);

    $this->actingAs($viewer)->get(route('inventory.transfers.index'))->assertForbidden();
    $this->actingAs($viewer)->get(route('inventory.transfers.show', $transfer->id))->assertForbidden();
});

test('a user of a third city gets 404 on the show page and sees nothing in any tab', function () {
    $transfer = transferPageMake($this, 'inTransit', [$this->assets[0]]);

    $this->actingAs($this->outsider)->get(route('inventory.transfers.show', $transfer->id))->assertNotFound();
    $this->actingAs($this->outsider)->get(route('inventory.transfers.index'))->assertOk();

    foreach (['incoming', 'outgoing', 'done'] as $tab) {
        expect(transferPageRefs($this->outsider, $tab))->toBe([]);
    }

    $this->actingAs($this->outsider)->get(route('inventory.transfers.show', 987654321))->assertNotFound();
});

test('the tabs list what each side may act on', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[0]]);
    $moving = transferPageMake($this, 'inTransit', [$this->assets[1]]);
    $received = transferPageMake($this, 'received', [$this->assets[2]]);
    $cancelled = transferPageMake($this, 'cancelled', []);

    $outgoing = [$draft->reference, $moving->reference];
    sort($outgoing);
    $done = [$received->reference, $cancelled->reference];
    sort($done);

    expect(transferPageRefs($this->sender, 'incoming'))->toBe([])
        ->and(transferPageRefs($this->sender, 'outgoing'))->toBe($outgoing)
        ->and(transferPageRefs($this->sender, 'done'))->toBe($done)
        ->and(transferPageRefs($this->receiver, 'incoming'))->toBe([$moving->reference])
        ->and(transferPageRefs($this->receiver, 'outgoing'))->toBe([])
        // A draft cancelled before it was sent never concerned the destination.
        ->and(transferPageRefs($this->receiver, 'done'))->toBe([$received->reference]);

    Livewire::actingAs($this->receiver)->withQueryParams(['tab' => 'incoming'])->test('inventory::transfers.index')
        ->assertSee($moving->reference)
        ->assertDontSee($draft->reference);
});

test('an unknown tab falls back to the first one', function () {
    Livewire::actingAs($this->sender)->withQueryParams(['tab' => 'nonsense'])->test('inventory::transfers.index')->assertSet('tab', 'incoming');
});

test('the index shows both ends, the counts and the status', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->dest->id]));
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0], $this->assets[1]], ['to_center_id' => $center->id]);
    TransferItem::query()->where('transfer_id', $moving->id)->where('asset_id', $this->assets[0]->id)->update(['received_at' => now()]);

    Livewire::actingAs($this->receiver)->withQueryParams(['tab' => 'incoming'])->test('inventory::transfers.index')
        ->assertSee($moving->reference)
        ->assertSee($this->source->name)
        ->assertSee($this->dest->name)
        ->assertSee($center->name)
        ->assertSee(TransferStatus::InTransit->label())
        ->assertSeeHtml('data-items="2"')
        ->assertSeeHtml('data-received="1"');
});

test('the index reads a flat number of queries however many transfers there are', function () {
    $countQueries = function (): int {
        Livewire::actingAs($this->sender)->withQueryParams(['tab' => 'outgoing'])->test('inventory::transfers.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($this->sender)->withQueryParams(['tab' => 'outgoing'])->test('inventory::transfers.index')->assertOk();

        return $queries;
    };

    $make = function (int $count): void {
        Activity::withoutRecording(function () use ($count): void {
            for ($i = 0; $i < $count; $i++) {
                $asset = Asset::factory()->forCity($this->source)->create();
                Transfer::factory()->inTransit()->holding([$asset])->create([
                    'from_city_id' => $this->source->id,
                    'to_city_id' => City::factory()->create()->id,
                    'to_center_id' => Center::factory()->create()->id,
                ]);
            }
        });
    };

    $make(3);
    $few = $countQueries();

    $make(12);
    $many = $countQueries();

    expect($many)->toBe($few);
});

test('?add= with a forged, out-of-scope or mixed-city id opens no modal and leaks nothing', function (array $ids) {
    $ids = array_map(fn (mixed $id): mixed => $id === 'foreign' ? $this->foreign->id : ($id === 'mine' ? $this->ids[0] : $id), $ids);

    Livewire::actingAs($this->sender)->withQueryParams(['add' => implode(',', $ids)])->test('inventory::transfers.index')
        ->assertSet('showAddModal', false)
        ->assertSet('addIds', [])
        ->assertDispatched('toast-show')
        ->assertDontSee($this->foreign->asset_tag)
        ->assertDontSee($this->assets[0]->asset_tag);
})->with([
    'a nonexistent id' => [['mine', 99999999]],
    'an asset of another city' => [['mine', 'foreign']],
    'only an asset of another city' => [['foreign']],
    'text' => [['mine', 'abc']],
]);

test('?add= with assets of two cities is refused for a user who may transfer in both', function () {
    $everywhere = transferPageUser($this->source, ['inventory.view-all', 'inventory.transfer']);

    Livewire::actingAs($everywhere)->withQueryParams(['add' => $this->ids[0].','.$this->foreign->id])->test('inventory::transfers.index')
        ->assertSet('showAddModal', false)
        ->assertDispatched('toast-show');

    Livewire::actingAs($everywhere)->withQueryParams(['add' => $this->ids[0].','.$this->ids[1]])->test('inventory::transfers.index')
        ->assertSet('showAddModal', true);
});

test('?add= for an asset the user may see but not transfer is refused', function () {
    $viewer = transferPageUser($this->source, ['inventory.view-city']);
    $maker = transferPageUser($this->source);

    Livewire::actingAs($viewer)->withQueryParams(['add' => (string) $this->ids[0]])->test('inventory::transfers.index')->assertForbidden();

    Livewire::actingAs($maker)->withQueryParams(['add' => (string) $this->ids[0]])->test('inventory::transfers.index')->assertSet('showAddModal', true);
});

test('add[]= is read like a comma list', function () {
    Livewire::actingAs($this->sender)->withQueryParams(['add' => [$this->ids[0], $this->ids[1]]])->test('inventory::transfers.index')
        ->assertSet('showAddModal', true)
        ->assertSet('addIds', [$this->ids[0], $this->ids[1]])
        ->assertSee($this->assets[0]->asset_tag);
});

test('the modal creates a new draft and goes to its page', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->dest->id]));

    Livewire::actingAs($this->sender)->withQueryParams(['add' => $this->ids[0].','.$this->ids[1]])->test('inventory::transfers.index')
        ->assertSet('showAddModal', true)
        ->set('addForm.mode', 'new')
        ->set('addForm.to_city_id', (string) $this->dest->id)
        ->set('addForm.to_center_id', (string) $center->id)
        ->set('addForm.notes', 'Two laptops for the new office')
        ->call('submitAdd')
        ->assertHasNoErrors()
        ->assertRedirect();

    $transfer = Transfer::query()->sole();

    expect($transfer->status)->toBe(TransferStatus::Draft)
        ->and($transfer->from_city_id)->toBe($this->source->id)
        ->and($transfer->to_city_id)->toBe($this->dest->id)
        ->and($transfer->to_center_id)->toBe($center->id)
        ->and($transfer->notes)->toBe('Two laptops for the new office')
        ->and($transfer->items()->pluck('asset_id')->sort()->values()->all())->toBe([$this->ids[0], $this->ids[1]]);
});

test('the modal needs a destination for a new transfer and refuses the same place', function () {
    $component = Livewire::actingAs($this->sender)->withQueryParams(['add' => (string) $this->ids[0]])->test('inventory::transfers.index')
        ->set('addForm.mode', 'new')
        ->call('submitAdd')
        ->assertHasErrors(['addForm.to_city_id'])
        ->set('addForm.to_city_id', (string) $this->source->id)
        ->call('submitAdd')
        ->assertHasErrors(['add']);

    expect(Transfer::query()->count())->toBe(0);
    $component->assertSet('showAddModal', true);
});

test('the modal adds to an existing draft of the same city and nowhere else', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[2]]);
    $foreignDraft = Activity::withoutRecording(fn () => Transfer::factory()->draft()->create(['from_city_id' => $this->third->id, 'to_city_id' => $this->dest->id]));
    $sentOne = transferPageMake($this, 'inTransit', []);

    $component = Livewire::actingAs($this->sender)->withQueryParams(['add' => $this->ids[0].','.$this->ids[1]])->test('inventory::transfers.index')
        ->assertSet('showAddModal', true);

    expect($component->instance()->draftOptions->pluck('id')->all())->toBe([$draft->id]);

    $component->set('addForm.mode', 'existing')->set('addForm.transfer_id', (string) $foreignDraft->id)->call('submitAdd');

    expect($foreignDraft->items()->count())->toBe(0)->and($draft->items()->count())->toBe(1);

    $component->set('addForm.transfer_id', (string) $sentOne->id)->call('submitAdd');

    expect($sentOne->items()->count())->toBe(0);

    $component->set('addForm.transfer_id', (string) $draft->id)->call('submitAdd')->assertRedirect(route('inventory.transfers.show', $draft->id));

    expect($draft->items()->pluck('asset_id')->sort()->values()->all())->toBe($this->ids);
});

test('an asset that went on another draft meanwhile is refused with a message, not a 500', function () {
    transferPageMake($this, 'draft', [$this->assets[0]]);

    $component = Livewire::actingAs($this->sender)->withQueryParams(['add' => (string) $this->ids[1]])->test('inventory::transfers.index')
        ->set('addForm.mode', 'new')
        ->set('addForm.to_city_id', (string) $this->dest->id);

    // Another user puts the same asset on a draft after the modal opened.
    transferPageMake($this, 'draft', [$this->assets[1]]);

    $component->call('submitAdd')
        ->assertHasErrors(['add'])
        ->assertSee(__('inventory.errors.transfer_asset_on_transfer', ['tag' => $this->assets[1]->asset_tag]))
        ->assertNoRedirect();
});

test('the source side sends a draft', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[0], $this->assets[1]]);

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $draft->id])
        ->assertSeeHtml('data-test="send-transfer"')
        ->assertSeeHtml('data-test="cancel-transfer"')
        ->assertSeeHtml('data-test="remove-item"')
        ->assertDontSeeHtml('data-test="receive-item"')
        ->assertDontSeeHtml('data-test="close-transfer"')
        ->call('openSend')
        ->assertSet('showSendModal', true)
        ->call('sendTransfer')
        ->assertSet('showSendModal', false);

    expect($draft->fresh()->status)->toBe(TransferStatus::InTransit)
        ->and($draft->fresh()->sent_by)->toBe($this->sender->id);
});

test('the source side cancels a draft', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[0]]);

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $draft->id])
        ->call('openCancel')
        ->assertSet('showCancelModal', true)
        ->call('cancelTransfer')
        ->assertSet('showCancelModal', false);

    expect($draft->fresh()->status)->toBe(TransferStatus::Cancelled);
});

test('the source side removes an item from a draft, and a forged asset id is a toast', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[0], $this->assets[1]]);

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $draft->id])
        ->call('removeItem', $this->foreign->id)
        ->assertDispatched('toast-show')
        ->call('removeItem', $this->ids[0]);

    expect($draft->items()->pluck('asset_id')->all())->toBe([$this->ids[1]]);
});

test('an empty draft cannot be sent: the refusal is a toast and the draft stays', function () {
    $draft = transferPageMake($this, 'draft', []);

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $draft->id])
        ->call('sendTransfer')
        ->assertDispatched('toast-show');

    expect($draft->fresh()->status)->toBe(TransferStatus::Draft);
});

test('the destination side confirms each item and the asset moves only then', function () {
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0], $this->assets[1]]);

    $page = Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $moving->id])
        ->assertSeeHtml('data-test="receive-item"')
        ->assertSeeHtml('data-test="close-transfer"')
        ->assertDontSeeHtml('data-test="send-transfer"')
        ->assertDontSeeHtml('data-test="cancel-transfer"')
        ->assertDontSeeHtml('data-test="remove-item"');

    expect($this->assets[0]->fresh()->city_id)->toBe($this->source->id);

    $page->call('openReceive', $this->ids[0])
        ->assertSet('showReceiveModal', true)
        ->set('receiveNote', 'Box slightly dented')
        ->call('receiveItem')
        ->assertSet('showReceiveModal', false);

    $item = TransferItem::query()->where('transfer_id', $moving->id)->where('asset_id', $this->ids[0])->sole();

    expect($this->assets[0]->fresh()->city_id)->toBe($this->dest->id)
        ->and($this->assets[1]->fresh()->city_id)->toBe($this->source->id)
        ->and($item->received_by)->toBe($this->receiver->id)
        ->and($item->note)->toBe('Box slightly dented')
        ->and($moving->fresh()->status)->toBe(TransferStatus::InTransit);

    $page->call('openReceive', $this->ids[1])->call('receiveItem');

    expect($moving->fresh()->status)->toBe(TransferStatus::Received);
});

test('a forged asset id on receive is refused as a toast and moves nothing', function () {
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0]]);

    Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $moving->id])
        ->call('openReceive', $this->foreign->id)
        ->call('receiveItem')
        ->assertDispatched('toast-show');

    expect($this->foreign->fresh()->city_id)->toBe($this->third->id)
        ->and($this->assets[0]->fresh()->city_id)->toBe($this->source->id);
});

test('the source side cannot receive or close, and the destination cannot send, cancel or remove', function () {
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0]]);
    $draft = transferPageMake($this, 'draft', [$this->assets[1]]);

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $moving->id])->call('openReceive', $this->ids[0])->assertForbidden();
    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $moving->id])->set('closeNote', 'x')->call('closeTransfer')->assertForbidden();
    Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $draft->id])->call('sendTransfer')->assertForbidden();
    Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $draft->id])->call('cancelTransfer')->assertForbidden();
    Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $draft->id])->call('removeItem', $this->ids[1])->assertForbidden();

    expect($moving->fresh()->status)->toBe(TransferStatus::InTransit)
        ->and($draft->fresh()->status)->toBe(TransferStatus::Draft)
        ->and($draft->items()->count())->toBe(1);
});

test('the destination closes a transfer with a note and the items left become missing', function () {
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0], $this->assets[1]]);

    $page = Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $moving->id])
        ->call('receiveItem')
        ->call('openReceive', $this->ids[0])
        ->call('receiveItem')
        ->call('openClose')
        ->assertSet('showCloseModal', true)
        ->assertSee($this->assets[1]->asset_tag)
        ->set('closeNote', '')
        ->call('closeTransfer')
        ->assertHasErrors(['closeNote' => __('inventory.errors.transfer_close_note_required')]);

    expect($moving->fresh()->status)->toBe(TransferStatus::InTransit);

    $page->set('closeNote', 'The second box never arrived')->call('closeTransfer')->assertHasNoErrors()->assertSet('showCloseModal', false);

    expect($moving->fresh()->status)->toBe(TransferStatus::Received)
        ->and($this->assets[1]->fresh()->status)->toBe(AssetStatus::Missing)
        ->and($this->assets[1]->fresh()->city_id)->toBe($this->source->id)
        ->and($this->assets[0]->fresh()->city_id)->toBe($this->dest->id);
});

test('the show page lists each item with its tag, link for who may see it, and the receipt', function () {
    $moving = transferPageMake($this, 'inTransit', [$this->assets[0]]);
    $other = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->third)->create());
    Activity::withoutRecording(fn () => TransferItem::factory()->create(['transfer_id' => $moving->id, 'asset_id' => $other->id]));

    $page = Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $moving->id])
        ->assertSee($moving->reference)
        ->assertSee($this->assets[0]->asset_tag)
        ->assertSee($other->asset_tag)
        ->assertSee(TransferStatus::InTransit->label());

    // The destination user sees no asset of the source city, so no link to either.
    $page->assertDontSeeHtml(route('inventory.assets.show', $this->assets[0]->id));

    Livewire::actingAs($this->sender)->test('inventory::transfers.show', ['transfer' => $moving->id])
        ->assertSeeHtml(route('inventory.assets.show', $this->assets[0]->id));
});

test('a draft is hidden from the destination index but opens for it by link, read only', function () {
    $draft = transferPageMake($this, 'draft', [$this->assets[0]]);

    expect(transferPageRefs($this->receiver, 'incoming'))->toBe([]);

    Livewire::actingAs($this->receiver)->test('inventory::transfers.show', ['transfer' => $draft->id])
        ->assertOk()
        ->assertDontSeeHtml('data-test="send-transfer"')
        ->assertDontSeeHtml('data-test="receive-item"');
});

test('the asset register shows the in-transit badge and reads a flat number of queries', function () {
    $admin = transferPageUser($this->source, ['inventory.view-all', 'inventory.transfer']);

    $countQueries = function () use ($admin): int {
        Livewire::actingAs($admin)->test('inventory::assets.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($admin)->test('inventory::assets.index')->assertOk();

        return $queries;
    };

    Asset::query()->delete();
    $first = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    transferPageMake($this, 'inTransit', [$first]);
    $few = $countQueries();

    Livewire::actingAs($admin)->test('inventory::assets.index')
        ->assertSee(__('inventory.transfers.badge.in_transit_to', ['city' => $this->dest->name]));

    Activity::withoutRecording(function (): void {
        for ($i = 0; $i < 12; $i++) {
            $asset = Asset::factory()->forCity($this->source)->create();
            Transfer::factory()->inTransit()->holding([$asset])->create(['from_city_id' => $this->source->id, 'to_city_id' => City::factory()->create()->id]);
        }
    });
    $many = $countQueries();

    expect($many)->toBe($few);
});

test('a draft does not show the in-transit badge', function () {
    transferPageMake($this, 'draft', [$this->assets[0]]);

    Livewire::actingAs($this->sender)->test('inventory::assets.index')
        ->assertDontSee(__('inventory.transfers.badge.in_transit_to', ['city' => $this->dest->name]));
});

test('the register offers checkboxes only to who may transfer, and only on assets that can go', function () {
    $moving = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    transferPageMake($this, 'inTransit', [$moving]);
    $broken = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->broken()->create());
    $viewer = transferPageUser($this->source, ['inventory.view-city']);

    $page = Livewire::actingAs($this->sender)->test('inventory::assets.index')
        ->assertSeeHtml('data-test="select-asset-'.$this->ids[0].'"')
        ->assertDontSeeHtml('data-test="select-asset-'.$moving->id.'"')
        ->assertDontSeeHtml('data-test="select-asset-'.$broken->id.'"');

    Livewire::actingAs($viewer)->test('inventory::assets.index')
        ->assertSee($this->assets[0]->asset_tag)
        ->assertDontSeeHtml('data-test="select-asset-');

    $page->set('selected', [$this->ids[0], $this->ids[1]])
        ->assertSeeHtml('data-test="add-to-transfer"')
        ->call('addToTransfer')
        ->assertRedirect(route('inventory.transfers.index', ['add' => $this->ids[0].','.$this->ids[1]]));
});

test('the bulk button refuses an id that is not a number and does nothing with none', function () {
    Livewire::actingAs($this->sender)->test('inventory::assets.index')
        ->set('selected', ['12abc'])
        ->call('addToTransfer')
        ->assertHasErrors(['selected.0'])
        ->assertNoRedirect()
        ->set('selected', [])
        ->call('addToTransfer')
        ->assertNoRedirect();
});

test('the asset page offers Add to transfer only for an in-stock asset that is not in transit', function () {
    $moving = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    transferPageMake($this, 'inTransit', [$moving]);
    $broken = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->broken()->create());
    $viewer = transferPageUser($this->source, ['inventory.view-city']);

    $link = route('inventory.transfers.index', ['add' => $this->ids[0]]);

    Livewire::actingAs($this->sender)->test('inventory::assets.show', ['asset' => $this->ids[0]])
        ->assertSeeHtml('data-test="add-to-transfer"')
        ->assertSeeHtml(e($link));

    Livewire::actingAs($this->sender)->test('inventory::assets.show', ['asset' => $moving->id])
        ->assertDontSeeHtml('data-test="add-to-transfer"')
        ->assertSee(__('inventory.transfers.badge.in_transit_to', ['city' => $this->dest->name]));

    Livewire::actingAs($this->sender)->test('inventory::assets.show', ['asset' => $broken->id])->assertDontSeeHtml('data-test="add-to-transfer"');
    Livewire::actingAs($viewer)->test('inventory::assets.show', ['asset' => $this->ids[0]])->assertDontSeeHtml('data-test="add-to-transfer"');
});

test('a sidebar entry for Transfers is offered only to who may open the page', function () {
    $pages = collect(app(InventoryDestinations::class)->pages())->keyBy('route');

    expect($pages)->toHaveKey('inventory.transfers.index')
        ->and($pages['inventory.transfers.index']['allows']($this->sender))->toBeTrue()
        ->and($pages['inventory.transfers.index']['allows'](transferPageUser($this->source, ['inventory.view-city'])))->toBeFalse();
});
