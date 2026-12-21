<?php

use App\Models\Permission;
use App\Support\Modules\Contracts\WorkItemSource;
use App\Support\Modules\ModuleRegistry;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Actions\Audits\CloseAudit;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Actions\Disposals\DecideDisposal;
use Modules\Inventory\Actions\Transfers\CloseTransfer;
use Modules\Inventory\Actions\Transfers\ReceiveTransferItem;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Inbox\DisposalDecisionWorkItems;
use Modules\Inventory\Support\Inbox\HandoverWorkItems;
use Modules\Inventory\Support\Inbox\IncomingTransferWorkItems;
use Modules\Inventory\Support\Inbox\OpenAuditWorkItems;

require_once __DIR__.'/HubHelpers.php';

/*
| I17: the four queues of Inventory as sources of "Waiting on me". Each item
| shows only for the person who can act on it, links to the page where they
| act, and disappears after the real Action. The counts are the ones the
| module's own pages report.
*/

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->away = City::factory()->create();
});

test('the module registers its four work item sources once', function () {
    $registered = array_count_values(array_map(get_class(...), app(ModuleRegistry::class)->workItemSources()));

    foreach ([HandoverWorkItems::class, IncomingTransferWorkItems::class, DisposalDecisionWorkItems::class, OpenAuditWorkItems::class] as $class) {
        expect($registered[$class] ?? 0)->toBe(1);
    }
});

test('the sources carry their keys and pages', function () {
    $user = hubUser($this->city, ['inventory.view-own', 'inventory.transfer', 'inventory.approve-disposal', 'inventory.audit']);

    $keys = [];

    foreach ([HandoverWorkItems::class => route('inventory.mine'), IncomingTransferWorkItems::class => route('inventory.transfers.index'), DisposalDecisionWorkItems::class => route('inventory.disposals.index'), OpenAuditWorkItems::class => route('inventory.audits.index')] as $class => $href) {
        $source = app($class);
        $keys[] = $source->key();

        expect($source)->toBeInstanceOf(WorkItemSource::class)
            ->and($source->href($user))->toBe($href)
            ->and($source->label())->not->toBe('')
            ->and($source->label())->not->toStartWith('inventory.hub');
    }

    expect($keys)->toBe(['inventory-handovers', 'inventory-transfers', 'inventory-disposals', 'inventory-audits']);
});

test('an unconfirmed handover waits on its holder only and goes away when the holder confirms', function () {
    $holder = hubUser($this->city, ['inventory.view-own']);
    $asset = hubHold(hubEmployee($holder), $this->city, false, ['purchase_price' => '999.00', 'currency' => 'USD']);
    hubHold(hubEmployee($holder), $this->city, true);
    $colleague = hubUser($this->city, ['inventory.view-own']);
    hubHold(hubEmployee($colleague), $this->city, false);
    $custody = Custody::query()->where('asset_id', $asset->id)->firstOrFail();
    $source = app(HandoverWorkItems::class);

    $items = $source->items($holder);

    expect($source->allows($holder))->toBeTrue()
        ->and($source->count($holder))->toBe(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0]['ref'])->toBe("inventory-custody:{$custody->id}:acknowledge")
        ->and($items[0]['title'])->toContain($asset->asset_tag)
        ->and($items[0]['href'])->toBe(route('inventory.mine'))
        ->and($items[0]['urgent'])->toBeFalse()
        ->and($items[0]['since']->getTimestamp())->toBe($custody->handed_at->getTimestamp())
        ->and(json_encode($items))->not->toContain('999');

    $page = Livewire::actingAs($holder)->test('inventory::mine.index')->instance();
    expect($page->pending)->toHaveCount($source->count($holder));

    $outsider = hubUser($this->city, []);
    expect($source->allows($outsider))->toBeFalse()->and($source->count($outsider))->toBe(0)->and($source->items($outsider))->toBe([]);

    $this->actingAs($holder);
    app(AcknowledgeCustody::class)->handle($custody);
    hubNextRequest();
    $source = app($source::class);

    expect($source->count($holder))->toBe(0)->and($source->items($holder))->toBe([]);
});

test('a user with no employee record has no handover waiting', function () {
    $user = User::factory()->create(['employee_id' => null]);
    $user->givePermissionTo(Permission::findOrCreate('inventory.view-own', 'web'));

    expect(app(HandoverWorkItems::class)->allows($user->fresh()))->toBeFalse();
});

test('an incoming transfer waits on the destination city only, matches the page, and goes away once received', function () {
    $transfer = hubInTransit($this->away, $this->city, 1);
    hubInTransit($this->city, $this->away, 1);
    $destination = hubUser($this->city, ['inventory.view-city', 'inventory.transfer']);
    $sender = hubUser($this->away, ['inventory.view-city', 'inventory.transfer']);
    $third = hubUser(City::factory()->create(), ['inventory.view-city', 'inventory.transfer']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $source = app(IncomingTransferWorkItems::class);

    $items = $source->items($destination);

    expect($source->count($destination))->toBe(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0]['ref'])->toBe("inventory-transfer:{$transfer->id}:receive")
        ->and($items[0]['title'])->toContain($transfer->reference)
        ->and($items[0]['href'])->toBe(route('inventory.transfers.show', $transfer))
        ->and($items[0]['urgent'])->toBeFalse()
        ->and($items[0]['since']->getTimestamp())->toBe($transfer->sent_at->getTimestamp())
        ->and($source->allows($plain))->toBeFalse()
        ->and($source->count($plain))->toBe(0);

    expect(Livewire::actingAs($destination)->test('inventory::transfers.index')->instance()->transfers->total())->toBe($source->count($destination));

    // The sending side waits for nothing: it has nothing to receive here.
    expect($source->count($sender))->toBe(1)->and($source->items($sender)[0]['ref'])->not->toBe($items[0]['ref'])
        ->and($source->count($third))->toBe(0);

    $this->actingAs($destination);
    app(ReceiveTransferItem::class)->handle($transfer, $transfer->items()->firstOrFail()->asset_id);
    hubNextRequest();
    $source = app($source::class);

    expect($source->count($destination))->toBe(0)->and($source->items($destination))->toBe([]);
});

test('closing a transfer takes it off the destination queue', function () {
    $transfer = hubInTransit($this->away, $this->city, 2);
    $destination = hubUser($this->city, ['inventory.view-city', 'inventory.transfer']);
    $source = app(IncomingTransferWorkItems::class);

    expect($source->count($destination))->toBe(1);

    $this->actingAs($destination);
    app(CloseTransfer::class)->handle($transfer, 'Two boxes never arrived');
    hubNextRequest();
    $source = app($source::class);

    expect($source->count($destination))->toBe(0);
});

test('a disposal waits on an approver of its city, never on its requester, and goes away when decided', function () {
    $requester = hubUser($this->city, ['inventory.dispose', 'inventory.approve-disposal']);
    $disposal = hubPendingDisposal($this->city, $requester);
    hubPendingDisposal($this->away, $requester);
    $approver = hubUser($this->city, ['inventory.approve-disposal']);
    $faraway = hubUser($this->away, ['inventory.approve-disposal']);
    $onlyRequests = hubUser($this->city, ['inventory.dispose']);
    $source = app(DisposalDecisionWorkItems::class);

    $items = $source->items($approver);

    expect($source->count($approver))->toBe(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0]['ref'])->toBe("inventory-disposal:{$disposal->id}:decide")
        ->and($items[0]['title'])->toContain($disposal->asset->asset_tag)
        ->and($items[0]['href'])->toBe(route('inventory.disposals.index'))
        ->and($items[0]['urgent'])->toBeFalse()
        ->and($items[0]['since']->getTimestamp())->toBe($disposal->created_at->getTimestamp())
        ->and(json_encode($items))->not->toContain('1234')
        ->and($source->allows($requester))->toBeTrue()
        ->and($source->count($requester))->toBe(0)
        ->and($source->items($requester))->toBe([])
        ->and($source->allows($onlyRequests))->toBeFalse()
        ->and($source->count($faraway))->toBe(1)
        ->and($source->items($faraway)[0]['ref'])->not->toBe($items[0]['ref']);

    expect(Livewire::actingAs($approver)->test('inventory::disposals.index')->instance()->disposals->total())->toBe($source->count($approver));

    $this->actingAs($approver);
    app(DecideDisposal::class)->handle($disposal, false, 'Still usable');
    hubNextRequest();
    $source = app($source::class);

    expect($source->count($approver))->toBe(0)->and($source->items($approver))->toBe([]);
});

test('an open audit waits on the people who audit its city and goes away when closed', function () {
    $audit = Audit::factory()->open()->create(['city_id' => $this->city->id]);
    Audit::factory()->closed()->create(['city_id' => $this->city->id]);
    Audit::factory()->open()->create(['city_id' => $this->away->id]);
    $auditor = hubUser($this->city, ['inventory.view-city', 'inventory.audit']);
    $plain = hubUser($this->city, ['inventory.view-city']);
    $source = app(OpenAuditWorkItems::class);

    $items = $source->items($auditor);

    expect($source->count($auditor))->toBe(1)
        ->and($items)->toHaveCount(1)
        ->and($items[0]['ref'])->toBe("inventory-audit:{$audit->id}:record")
        ->and($items[0]['href'])->toBe(route('inventory.audits.show', $audit))
        ->and($items[0]['urgent'])->toBeFalse()
        ->and($items[0]['since']->getTimestamp())->toBe($audit->started_at->getTimestamp())
        ->and($source->allows($plain))->toBeFalse()
        ->and($source->count($plain))->toBe(0);

    $page = Livewire::actingAs($auditor)->test('inventory::audits.index')->instance()->audits;
    expect($page->getCollection()->filter(fn (Audit $row): bool => $row->isOpen())->count())->toBe($source->count($auditor));

    $this->actingAs($auditor);
    app(CloseAudit::class)->handle($audit);
    hubNextRequest();
    $source = app($source::class);

    expect($source->count($auditor))->toBe(0)->and($source->items($auditor))->toBe([]);
});

test('every item of every source is listed on the Waiting on me page with its link', function () {
    $user = hubUser($this->city, ['inventory.view-own', 'inventory.view-city', 'inventory.transfer', 'inventory.approve-disposal', 'inventory.audit']);
    $asset = hubHold(hubEmployee($user), $this->city);
    $transfer = hubInTransit($this->away, $this->city);
    $disposal = hubPendingDisposal($this->city, hubUser($this->city, ['inventory.dispose']));
    $audit = Audit::factory()->open()->create(['city_id' => $this->city->id]);

    $rows = Livewire::actingAs($user)->test('pages::waiting.index')->instance()->everything->keyBy('ref');

    expect($rows->keys()->all())->toContain("inventory-transfer:{$transfer->id}:receive", "inventory-disposal:{$disposal->id}:decide", "inventory-audit:{$audit->id}:record")
        ->and($rows->filter(fn (array $row): bool => str_starts_with($row['ref'], 'inventory-custody:'))->count())->toBe(1)
        ->and($rows["inventory-audit:{$audit->id}:record"]['href'])->toBe(route('inventory.audits.show', $audit))
        ->and($asset->asset_tag)->not->toBe('');
});
