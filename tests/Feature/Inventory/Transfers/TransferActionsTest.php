<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Models\UserNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Transfers\AddTransferItems;
use Modules\Inventory\Actions\Transfers\CancelTransfer;
use Modules\Inventory\Actions\Transfers\CloseTransfer;
use Modules\Inventory\Actions\Transfers\CreateTransfer;
use Modules\Inventory\Actions\Transfers\ReceiveTransferItem;
use Modules\Inventory\Actions\Transfers\RemoveTransferItem;
use Modules\Inventory\Actions\Transfers\SendTransfer;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Models\TransferItem;

/*
| The transfer Actions (I12, contracts §5, §6.3–§6.5, §8): IT in the source
| city lists what is sent, the destination confirms each item, and an asset
| changes place only when it is received. Every refusal writes nothing.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function transferActionUser(City $city, array $permissions = ['inventory.view-city', 'inventory.transfer']): User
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
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function transferActionData(City $from, City $to, array $overrides = []): array
{
    return ['from_city_id' => $from->id, 'to_city_id' => $to->id, ...$overrides];
}

/**
 * Counts of everything a refused transfer write could have left behind.
 *
 * @return array{transfers: int, items: int, activities: int}
 */
function transferWrites(): array
{
    return [
        'transfers' => Transfer::query()->count(),
        'items' => TransferItem::query()->count(),
        'activities' => Activity::query()->count(),
    ];
}

/** A draft of the first two assets (or $ids), made as the sender. */
function transferActionDraft(object $test, ?array $ids = null): Transfer
{
    $test->actingAs($test->sender);

    return app(CreateTransfer::class)->handle($test->data, $ids ?? array_slice($test->ids, 0, 2));
}

/** An in-transit transfer of the first two assets, sent by the sender. */
function transferActionSent(object $test): Transfer
{
    return app(SendTransfer::class)->handle(transferActionDraft($test));
}

/**
 * One refused create: the data, the ids and the message the refusal carries.
 *
 * @return array{0: array<string, mixed>, 1: list<int>, 2: string}
 */
function transferActionRefusal(object $t, string $case): array
{
    $center = fn (City $city, array $attributes = []): Center => Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $city->id, ...$attributes]));
    $tag = $t->assets[0]->asset_tag;

    switch ($case) {
        case 'no assets':
            return [$t->data, [], __('inventory.errors.transfer_no_assets')];
        case 'an unknown asset':
            return [$t->data, [$t->ids[0], 99999999], __('inventory.errors.transfer_unknown_asset')];
        case 'a foreign asset among valid ones':
            $foreign = Activity::withoutRecording(fn () => Asset::factory()->forCity($t->third)->create());

            return [$t->data, [$t->ids[0], $foreign->id], __('inventory.errors.transfer_asset_outside_source', ['tag' => $foreign->asset_tag])];
        case 'an asset in another center than the chosen one':
            return [[...$t->data, 'from_center_id' => $center($t->source)->id], [$t->ids[0]], __('inventory.errors.transfer_asset_outside_source', ['tag' => $tag])];
        case 'an asset that is broken':
            $t->assets[0]->forceFill(['status' => AssetStatus::Broken])->saveQuietly();

            return [$t->data, [$t->ids[0]], __('inventory.errors.transfer_asset_not_in_stock', ['tag' => $tag])];
        case 'an asset with an open custody':
            Activity::withoutRecording(fn () => Custody::factory()->create(['asset_id' => $t->ids[0]]));

            return [$t->data, [$t->ids[0]], __('inventory.errors.transfer_asset_handed_over', ['tag' => $tag])];
        case 'an asset already on a draft':
            transferActionDraft($t, [$t->ids[0]]);

            return [$t->data, [$t->ids[0]], __('inventory.errors.transfer_asset_on_transfer', ['tag' => $tag])];
        case 'an unknown destination city':
            return [[...$t->data, 'to_city_id' => 99999999], [$t->ids[0]], __('inventory.errors.transfer_destination_unknown')];
        case 'a destination center of another city':
            return [[...$t->data, 'to_center_id' => $center($t->third)->id], [$t->ids[0]], __('inventory.errors.center_outside_city')];
        case 'an inactive destination center':
            return [[...$t->data, 'to_center_id' => $center($t->dest, ['is_active' => false])->id], [$t->ids[0]], __('inventory.errors.transfer_center_inactive')];
        case 'a source center of another city':
            return [[...$t->data, 'from_center_id' => $center($t->third)->id], [$t->ids[0]], __('inventory.errors.center_outside_city')];
        case 'the same city without centers':
            return [transferActionData($t->source, $t->source), [$t->ids[0]], __('inventory.errors.transfer_same_place')];
        default:
            $same = $center($t->source);
            $t->assets[0]->forceFill(['center_id' => $same->id])->saveQuietly();

            return [transferActionData($t->source, $t->source, ['from_center_id' => $same->id, 'to_center_id' => $same->id]), [$t->ids[0]], __('inventory.errors.transfer_same_place')];
    }
}

beforeEach(function () {
    [$this->source, $this->dest, $this->third, $this->assets] = Activity::withoutRecording(function (): array {
        $source = City::factory()->create();

        return [$source, City::factory()->create(), City::factory()->create(), Asset::factory()->forCity($source)->count(3)->create()];
    });

    $this->sender = transferActionUser($this->source);
    $this->receiver = transferActionUser($this->dest);
    $this->outsider = transferActionUser($this->third);
    $this->ids = $this->assets->pluck('id')->all();
    $this->data = transferActionData($this->source, $this->dest);
});

test('a draft is created for assets in stock in the source city', function () {
    $this->actingAs($this->sender);

    $transfer = app(CreateTransfer::class)->handle($this->data, $this->ids)->fresh();

    expect($transfer->status)->toBe(TransferStatus::Draft)
        ->and($transfer->reference)->toBe('TR-'.now()->year.'-0001')
        ->and($transfer->from_city_id)->toBe($this->source->id)
        ->and($transfer->to_city_id)->toBe($this->dest->id)
        ->and($transfer->from_center_id)->toBeNull()
        ->and($transfer->to_center_id)->toBeNull()
        ->and($transfer->created_by)->toBe($this->sender->id)
        ->and($transfer->sent_at)->toBeNull()
        ->and($transfer->items()->pluck('asset_id')->sort()->values()->all())->toBe($this->ids)
        ->and($transfer->items()->whereNotNull('received_at')->count())->toBe(0);

    $created = Activity::query()->where('event', 'inventory_transfer.created')->sole();

    expect($created->subject_type)->toBe('inventory_transfer')
        ->and($created->subject_id)->toBe($transfer->id)
        ->and($created->module)->toBe('inventory')
        ->and($created->actor_id)->toBe($this->sender->id)
        ->and($created->shouldNotify())->toBeFalse()
        ->and($created->properties['label'])->toBe($transfer->reference)
        ->and($created->properties['from_city']['en'])->toBe($this->source->name_en)
        ->and($created->properties['to_city']['ar'])->toBe($this->dest->name_ar);
});

test('references count up inside a year and start again when the year changes', function () {
    $this->actingAs($this->sender);
    $this->travelTo(now()->setDate(2031, 12, 30));

    $first = app(CreateTransfer::class)->handle($this->data, [$this->ids[0]]);
    $second = app(CreateTransfer::class)->handle($this->data, [$this->ids[1]]);

    $this->travelTo(now()->setDate(2032, 1, 2));
    $next = app(CreateTransfer::class)->handle($this->data, [$this->ids[2]]);

    expect($first->reference)->toBe('TR-2031-0001')
        ->and($second->reference)->toBe('TR-2031-0002')
        ->and($next->reference)->toBe('TR-2032-0001');
});

test('a transfer can go from one center to another center of the same city', function () {
    [$from, $to, $asset] = Activity::withoutRecording(function (): array {
        $from = Center::factory()->create(['city_id' => $this->source->id]);
        $to = Center::factory()->create(['city_id' => $this->source->id]);

        return [$from, $to, Asset::factory()->forCity($this->source)->create(['center_id' => $from->id])];
    });
    $this->actingAs($this->sender);

    $transfer = app(CreateTransfer::class)->handle(
        transferActionData($this->source, $this->source, ['from_center_id' => $from->id, 'to_center_id' => $to->id]),
        [$asset->id],
    )->fresh();

    expect($transfer->from_center_id)->toBe($from->id)
        ->and($transfer->to_center_id)->toBe($to->id);
});

test('duplicate asset ids count once', function () {
    $this->actingAs($this->sender);

    $transfer = app(CreateTransfer::class)->handle($this->data, [$this->ids[0], $this->ids[0], (string) $this->ids[0]]);

    expect($transfer->items()->count())->toBe(1);
});

test('a refused create writes nothing', function (string $case) {
    $this->actingAs($this->sender);
    [$data, $ids, $message] = transferActionRefusal($this, $case);
    $before = transferWrites();

    expect(fn () => app(CreateTransfer::class)->handle($data, $ids))->toThrow(InvalidAssetState::class, $message)
        ->and(transferWrites())->toBe($before);
})->with([
    'no assets',
    'an unknown asset',
    'a foreign asset among valid ones',
    'an asset in another center than the chosen one',
    'an asset that is broken',
    'an asset with an open custody',
    'an asset already on a draft',
    'an unknown destination city',
    'a destination center of another city',
    'an inactive destination center',
    'a source center of another city',
    'the same city without centers',
    'the same center',
]);

test('create needs inventory.transfer in the source city', function () {
    $viewer = transferActionUser($this->source, ['inventory.view-city']);
    $before = transferWrites();

    foreach ([$viewer, $this->receiver, $this->outsider] as $user) {
        $this->actingAs($user);

        expect(fn () => app(CreateTransfer::class)->handle($this->data, $this->ids))->toThrow(AuthorizationException::class);
    }

    expect(transferWrites())->toBe($before);
});

test('items are added to a draft, one already there is skipped, and the batch is all or nothing', function () {
    $draft = transferActionDraft($this);

    $added = app(AddTransferItems::class)->handle($draft, [$this->ids[1], $this->ids[2]]);

    expect($added->items()->count())->toBe(3)
        ->and(Activity::query()->where('event', 'inventory_transfer.items_added')->count())->toBe(1);

    $foreign = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->third)->create());
    $spare = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    $before = transferWrites();

    expect(fn () => app(AddTransferItems::class)->handle($draft, [$spare->id, $foreign->id]))->toThrow(InvalidAssetState::class)
        ->and(transferWrites())->toBe($before);

    app(AddTransferItems::class)->handle($draft, [$this->ids[0]]);

    expect(transferWrites())->toBe($before);
});

test('adding follows the create rules and only works on a draft', function () {
    $sent = transferActionSent($this);
    $spare = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    $other = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->source)->create());
    $draft = app(CreateTransfer::class)->handle($this->data, [$other->id]);

    expect(fn () => app(AddTransferItems::class)->handle($sent, [$spare->id]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_draft'))
        ->and(fn () => app(AddTransferItems::class)->handle($draft, [$this->ids[0]]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_on_transfer', ['tag' => $this->assets[0]->asset_tag]))
        ->and(fn () => app(AddTransferItems::class)->handle($draft, []))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_no_assets'))
        ->and($draft->items()->count())->toBe(1);
});

test('an item is removed from a draft, and one that is not on it is refused', function () {
    $draft = transferActionDraft($this);

    app(RemoveTransferItem::class)->handle($draft, $this->ids[0]);

    expect($draft->items()->pluck('asset_id')->all())->toBe([$this->ids[1]])
        ->and(Activity::query()->where('event', 'inventory_transfer.item_removed')->count())->toBe(1)
        ->and(fn () => app(RemoveTransferItem::class)->handle($draft, $this->ids[2]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_item_missing'))
        ->and(fn () => app(RemoveTransferItem::class)->handle($draft, $this->ids[0]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_item_missing'));

    $sent = app(SendTransfer::class)->handle($draft);

    expect(fn () => app(RemoveTransferItem::class)->handle($sent, $this->ids[1]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_draft'))
        ->and($sent->items()->count())->toBe(1);
});

test('only the source side edits, sends or cancels a draft', function () {
    $draft = transferActionDraft($this);
    $before = transferWrites();

    foreach ([$this->receiver, $this->outsider, transferActionUser($this->source, ['inventory.view-city'])] as $user) {
        $this->actingAs($user);

        expect(fn () => app(AddTransferItems::class)->handle($draft, [$this->ids[2]]))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemoveTransferItem::class)->handle($draft, $this->ids[0]))->toThrow(AuthorizationException::class)
            ->and(fn () => app(SendTransfer::class)->handle($draft))->toThrow(AuthorizationException::class)
            ->and(fn () => app(CancelTransfer::class)->handle($draft))->toThrow(AuthorizationException::class);
    }

    expect(transferWrites())->toBe($before)
        ->and($draft->fresh()->status)->toBe(TransferStatus::Draft);
});

test('sending moves a draft in transit and records who and when', function () {
    $draft = transferActionDraft($this);

    $sent = app(SendTransfer::class)->handle($draft)->fresh();

    expect($sent->status)->toBe(TransferStatus::InTransit)
        ->and($sent->sent_by)->toBe($this->sender->id)
        ->and($sent->sent_at)->not->toBeNull()
        ->and($sent->received_at)->toBeNull()
        ->and(Asset::query()->whereIn('id', $this->ids)->pluck('city_id')->unique()->all())->toBe([$this->source->id]);

    $activity = Activity::query()->where('event', 'inventory_transfer.sent')->sole();

    expect($activity->shouldNotify())->toBeTrue()
        ->and($activity->properties['to_city_id'])->toBe($this->dest->id);
});

test('an empty draft, or one that is no longer a draft, is not sent', function () {
    $draft = transferActionDraft($this, [$this->ids[0]]);
    app(RemoveTransferItem::class)->handle($draft, $this->ids[0]);

    expect(fn () => app(SendTransfer::class)->handle($draft))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_empty'));

    $sent = transferActionSent($this);

    expect(fn () => app(SendTransfer::class)->handle($sent))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_draft'));
});

test('a send fails and names the asset when it changed while the draft waited', function (string $change) {
    $draft = transferActionDraft($this);
    $asset = $this->assets[1];

    match ($change) {
        'handed over' => Activity::withoutRecording(function () use ($asset): void {
            Custody::factory()->create(['asset_id' => $asset->id]);
            $asset->forceFill(['status' => AssetStatus::InUse])->saveQuietly();
        }),
        'reported broken' => $asset->forceFill(['status' => AssetStatus::Broken])->saveQuietly(),
        'open custody on a stock asset' => Activity::withoutRecording(fn () => Custody::factory()->create(['asset_id' => $asset->id])),
        default => $asset->forceFill(['city_id' => City::factory()->create()->id])->saveQuietly(),
    };

    $before = Activity::query()->count();

    expect(fn () => app(SendTransfer::class)->handle($draft))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_asset_not_sendable', ['tag' => $asset->asset_tag]))
        ->and($draft->fresh()->status)->toBe(TransferStatus::Draft)
        ->and($draft->fresh()->sent_at)->toBeNull()
        ->and(Activity::query()->count())->toBe($before);
})->with(['handed over', 'reported broken', 'open custody on a stock asset', 'registered in another city']);

test('sending notifies the users with inventory.transfer in the destination city, and nobody else', function () {
    $secondDestinationIt = transferActionUser($this->dest);
    $destinationViewer = transferActionUser($this->dest, ['inventory.view-city']);
    $sourceColleague = transferActionUser($this->source);
    $draft = transferActionDraft($this);

    app(SendTransfer::class)->handle($draft);

    $row = UserNotification::query()->forUser($this->receiver)->sole();

    expect($row->data['key'])->toBe('notifications.events.inventory_transfer.sent')
        ->and($row->module)->toBe('inventory')
        ->and(UserNotification::query()->forUser($secondDestinationIt)->count())->toBe(1)
        ->and(UserNotification::query()->forUser($destinationViewer)->count())->toBe(0)
        ->and(UserNotification::query()->forUser($sourceColleague)->count())->toBe(0)
        ->and(UserNotification::query()->forUser($this->sender)->count())->toBe(0)
        ->and(UserNotification::query()->forUser($this->outsider)->count())->toBe(0);
});

test('a user who holds inventory.transfer in every city is told too', function () {
    $manager = transferActionUser($this->third, ['inventory.view-all', 'inventory.transfer']);
    $draft = transferActionDraft($this);

    app(SendTransfer::class)->handle($draft);

    expect(UserNotification::query()->forUser($manager)->count())->toBe(1);
});

test('a send that rolls back writes nothing and notifies nobody', function () {
    $draft = transferActionDraft($this);
    $before = transferWrites();
    Event::listen('eloquent.updated: '.Transfer::class, function (): void {
        throw new RuntimeException('Simulated failure after the transfer was updated');
    });

    expect(fn () => app(SendTransfer::class)->handle($draft))->toThrow(RuntimeException::class)
        ->and($draft->fresh()->status)->toBe(TransferStatus::Draft)
        ->and(transferWrites())->toBe($before)
        ->and(UserNotification::query()->forUser($this->receiver)->count())->toBe(0);
});

test('receiving moves the asset to the destination and keeps it in stock', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->dest->id]));
    $this->actingAs($this->sender);
    $transfer = app(CreateTransfer::class)->handle([...$this->data, 'to_center_id' => $center->id], $this->ids);
    app(SendTransfer::class)->handle($transfer);
    $asset = $this->assets[0];
    $tag = $asset->asset_tag;

    expect($asset->fresh()->city_id)->toBe($this->source->id);

    $this->actingAs($this->receiver);
    $item = app(ReceiveTransferItem::class)->handle($transfer, $asset->id, 'Box was dented');

    $asset = $asset->fresh();

    expect($item->received_at)->not->toBeNull()
        ->and($item->fresh()->received_by)->toBe($this->receiver->id)
        ->and($item->fresh()->note)->toBe('Box was dented')
        ->and($asset->city_id)->toBe($this->dest->id)
        ->and($asset->center_id)->toBe($center->id)
        ->and($asset->status)->toBe(AssetStatus::InStock)
        ->and($asset->asset_tag)->toBe($tag)
        ->and($transfer->fresh()->status)->toBe(TransferStatus::InTransit);

    $activity = Activity::query()->where('event', 'inventory_asset.transferred')->sole();

    expect($activity->subject_type)->toBe('inventory_asset')
        ->and($activity->subject_id)->toBe($asset->id)
        ->and($activity->changes['city_id'])->toBe([$this->source->id, $this->dest->id])
        ->and($activity->properties['names']['city_id'][0]['en'])->toBe($this->source->name_en)
        ->and($activity->properties['names']['city_id'][1]['ar'])->toBe($this->dest->name_ar)
        ->and($activity->properties['names']['center_id'][1]['en'])->toBe($center->name_en)
        ->and($activity->properties['transfer'])->toBe($transfer->reference)
        ->and($activity->shouldNotify())->toBeFalse()
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->where('subject_id', $asset->id)->count())->toBe(1)
        ->and(Activity::query()->where('event', 'inventory_transfer.item_received')->count())->toBe(1);
});

test('a transfer with no destination center leaves the asset without a center', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->source->id]));
    $this->assets[0]->forceFill(['center_id' => $center->id])->saveQuietly();
    $this->actingAs($this->sender);
    $transfer = app(SendTransfer::class)->handle(app(CreateTransfer::class)->handle($this->data, [$this->ids[0]]));

    $this->actingAs($this->receiver);
    app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0]);

    expect($this->assets[0]->fresh()->center_id)->toBeNull()
        ->and($this->assets[0]->fresh()->city_id)->toBe($this->dest->id);
});

test('receiving the last item completes the transfer', function () {
    $transfer = transferActionSent($this);
    $this->actingAs($this->receiver);

    app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0]);

    expect($transfer->fresh()->status)->toBe(TransferStatus::InTransit)
        ->and($transfer->fresh()->received_at)->toBeNull();

    app(ReceiveTransferItem::class)->handle($transfer, $this->ids[1]);

    $transfer = $transfer->fresh();

    expect($transfer->status)->toBe(TransferStatus::Received)
        ->and($transfer->received_by)->toBe($this->receiver->id)
        ->and($transfer->received_at)->not->toBeNull();
});

test('receiving an item twice changes nothing and logs nothing more', function () {
    $transfer = transferActionSent($this);
    $this->actingAs($this->receiver);

    $first = app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0], 'First note');
    $activities = Activity::query()->count();
    $second = app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0], 'Second note');

    expect($second->received_at->equalTo($first->received_at))->toBeTrue()
        ->and($second->fresh()->note)->toBe('First note')
        ->and(Activity::query()->count())->toBe($activities)
        ->and(Activity::query()->where('event', 'inventory_asset.transferred')->count())->toBe(1);
});

test('receiving refuses an asset that is not on the transfer, and a transfer that is not in transit', function () {
    $transfer = transferActionSent($this);
    $stranger = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->dest)->create());
    $draft = Activity::withoutRecording(fn () => Transfer::factory()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));
    $before = transferWrites();
    $this->actingAs($this->receiver);

    expect(fn () => app(ReceiveTransferItem::class)->handle($transfer, $stranger->id))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_item_missing'))
        ->and(fn () => app(ReceiveTransferItem::class)->handle($transfer, $this->ids[2]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_item_missing'))
        ->and(fn () => app(ReceiveTransferItem::class)->handle($draft, $this->ids[0]))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_in_transit'))
        ->and(transferWrites())->toBe($before)
        ->and($stranger->fresh()->city_id)->toBe($this->dest->id)
        ->and($this->assets[2]->fresh()->city_id)->toBe($this->source->id);
});

test('only the destination side receives or closes', function () {
    $transfer = transferActionSent($this);
    $before = transferWrites();

    foreach ([$this->sender, $this->outsider, transferActionUser($this->dest, ['inventory.view-city'])] as $user) {
        $this->actingAs($user);

        expect(fn () => app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0]))->toThrow(AuthorizationException::class)
            ->and(fn () => app(CloseTransfer::class)->handle($transfer, 'Lost on the road'))->toThrow(AuthorizationException::class);
    }

    expect(transferWrites())->toBe($before)
        ->and($this->assets[0]->fresh()->city_id)->toBe($this->source->id)
        ->and($transfer->fresh()->status)->toBe(TransferStatus::InTransit);
});

test('closing marks what was not received as missing and ends the transfer', function () {
    $transfer = transferActionSent($this);
    $this->actingAs($this->receiver);
    app(ReceiveTransferItem::class)->handle($transfer, $this->ids[0]);

    $closed = app(CloseTransfer::class)->handle($transfer, 'The driver lost one box')->fresh();

    $received = $this->assets[0]->fresh();
    $lost = $this->assets[1]->fresh();

    expect($closed->status)->toBe(TransferStatus::Received)
        ->and($closed->received_by)->toBe($this->receiver->id)
        ->and($closed->received_at)->not->toBeNull()
        ->and($closed->notes)->toContain('The driver lost one box')
        ->and($received->city_id)->toBe($this->dest->id)
        ->and($received->status)->toBe(AssetStatus::InStock)
        ->and($lost->status)->toBe(AssetStatus::Missing)
        ->and($lost->city_id)->toBe($this->source->id)
        ->and($this->assets[2]->fresh()->status)->toBe(AssetStatus::InStock);

    $activity = Activity::query()->where('event', 'inventory_asset.missing_in_transfer')->sole();

    expect($activity->subject_id)->toBe($lost->id)
        ->and($activity->changes['status'])->toBe([AssetStatus::InStock->value, AssetStatus::Missing->value])
        ->and($activity->properties['transfer'])->toBe($transfer->reference)
        ->and($activity->shouldNotify())->toBeFalse()
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->where('subject_id', $lost->id)->count())->toBe(1)
        ->and(Activity::query()->where('event', 'inventory_transfer.closed')->count())->toBe(1);
});

test('closing needs a note and keeps the notes already on the transfer', function () {
    $this->actingAs($this->sender);
    $draft = app(CreateTransfer::class)->handle([...$this->data, 'notes' => 'Handle with care'], [$this->ids[0]]);
    $transfer = app(SendTransfer::class)->handle($draft);
    $this->actingAs($this->receiver);

    foreach (['', "  \n "] as $blank) {
        expect(fn () => app(CloseTransfer::class)->handle($transfer, $blank))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_close_note_required'));
    }

    expect($transfer->fresh()->status)->toBe(TransferStatus::InTransit)
        ->and($this->assets[0]->fresh()->status)->toBe(AssetStatus::InStock);

    app(CloseTransfer::class)->handle($transfer, 'Never arrived');

    expect($transfer->fresh()->notes)->toBe("Handle with care\nNever arrived");
});

test('only an in-transit transfer is closed', function () {
    $draft = Activity::withoutRecording(fn () => Transfer::factory()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));
    $this->actingAs($this->receiver);

    expect(fn () => app(CloseTransfer::class)->handle($draft, 'Too early'))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_in_transit'));

    $transfer = transferActionSent($this);
    $this->actingAs($this->receiver);
    app(CloseTransfer::class)->handle($transfer, 'Lost');

    expect(fn () => app(CloseTransfer::class)->handle($transfer, 'Again'))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_in_transit'));
});

test('closing leaves an asset already reported missing as it is', function () {
    $transfer = transferActionSent($this);
    $this->assets[1]->forceFill(['status' => AssetStatus::Missing])->saveQuietly();
    $this->actingAs($this->receiver);

    app(CloseTransfer::class)->handle($transfer, 'Gone');

    expect($this->assets[1]->fresh()->status)->toBe(AssetStatus::Missing)
        ->and(Activity::query()->where('event', 'inventory_asset.missing_in_transfer')->count())->toBe(1);
});

test('a draft is cancelled, its items stay as a record, and its assets are free again', function () {
    $draft = transferActionDraft($this);

    $cancelled = app(CancelTransfer::class)->handle($draft)->fresh();

    expect($cancelled->status)->toBe(TransferStatus::Cancelled)
        ->and($cancelled->items()->count())->toBe(2)
        ->and(Activity::query()->where('event', 'inventory_transfer.cancelled')->count())->toBe(1);

    $again = app(CreateTransfer::class)->handle($this->data, [$this->ids[0]]);

    expect($again->items()->count())->toBe(1);
});

test('a transfer that is in transit, received or cancelled is not cancelled', function () {
    $sent = transferActionSent($this);
    $received = Activity::withoutRecording(fn () => Transfer::factory()->received()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));
    $cancelled = Activity::withoutRecording(fn () => Transfer::factory()->cancelled()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]));
    $this->actingAs($this->sender);

    foreach ([$sent, $received, $cancelled] as $transfer) {
        expect(fn () => app(CancelTransfer::class)->handle($transfer))->toThrow(InvalidAssetState::class, __('inventory.errors.transfer_not_draft'));
    }

    expect($sent->fresh()->status)->toBe(TransferStatus::InTransit);
});

test('the policy lets the source side and the destination side see a transfer and nobody else', function () {
    $transfer = Transfer::factory()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]);
    $viewer = transferActionUser($this->source, ['inventory.view-city']);

    expect(Gate::forUser($this->sender)->allows('view', $transfer))->toBeTrue()
        ->and(Gate::forUser($this->receiver)->allows('view', $transfer))->toBeTrue()
        ->and(Gate::forUser($this->outsider)->allows('view', $transfer))->toBeFalse()
        ->and(Gate::forUser($viewer)->allows('view', $transfer))->toBeFalse()
        ->and(Gate::forUser($this->sender)->allows('viewAny', Transfer::class))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows('viewAny', Transfer::class))->toBeFalse()
        ->and(Gate::forUser($this->sender)->allows('create', [Transfer::class, $this->source->id]))->toBeTrue()
        ->and(Gate::forUser($this->sender)->allows('create', [Transfer::class, $this->dest->id]))->toBeFalse()
        ->and(Gate::forUser($this->sender)->allows('receive', $transfer))->toBeFalse()
        ->and(Gate::forUser($this->receiver)->allows('receive', $transfer))->toBeTrue()
        ->and(Gate::forUser($this->receiver)->allows('send', $transfer))->toBeFalse();
});

test('visibleTo shows a user the transfers that leave or arrive in their cities', function () {
    $leaving = Transfer::factory()->create(['from_city_id' => $this->source->id, 'to_city_id' => $this->dest->id]);
    $other = Transfer::factory()->create(['from_city_id' => $this->third->id, 'to_city_id' => $this->third->id]);
    $viewAll = transferActionUser($this->third, ['inventory.view-all', 'inventory.transfer']);
    $nothing = transferActionUser($this->source, ['inventory.view-city']);

    expect(Transfer::query()->visibleTo($this->sender)->pluck('id')->all())->toBe([$leaving->id])
        ->and(Transfer::query()->visibleTo($this->receiver)->pluck('id')->all())->toBe([$leaving->id])
        ->and(Transfer::query()->visibleTo($this->outsider)->pluck('id')->all())->toBe([$other->id])
        ->and(Transfer::query()->visibleTo($viewAll)->count())->toBe(2)
        ->and(Transfer::query()->visibleTo($nothing)->count())->toBe(0);
});

test('I19-m3: receiving refuses an asset that is no longer in stock and moves nothing', function () {
    $this->actingAs($this->sender);
    $transfer = app(CreateTransfer::class)->handle($this->data, $this->ids);
    app(SendTransfer::class)->handle($transfer);
    $asset = $this->assets[0];

    Activity::withoutRecording(fn () => Asset::query()->whereKey($asset->id)->update(['status' => AssetStatus::Missing->value]));

    $this->actingAs($this->receiver);

    expect(fn () => app(ReceiveTransferItem::class)->handle($transfer, $asset->id))->toThrow(InvalidAssetState::class)
        ->and($asset->fresh()->city_id)->toBe($this->source->id)
        ->and($transfer->items()->where('asset_id', $asset->id)->first()->isReceived())->toBeFalse();
});
