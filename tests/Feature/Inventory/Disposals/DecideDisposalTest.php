<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Models\UserNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Actions\Disposals\DecideDisposal;
use Modules\Inventory\Actions\Disposals\RequestDisposal;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\Transfer;

/*
| DecideDisposal (I13, contracts §5, §6.6): the approver of the asset city
| approves or rejects a pending request; an approval retires the asset in the
| same transaction (Sold or Disposed), closes an open custody and cannot be
| undone; the requester can never decide their own request.
*/

/**
 * @param  list<string>  $permissions
 */
function decideTestUser(City $city, array $permissions): User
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
 * A pending request made by $this->requester.
 *
 * @param  array<string, mixed>  $data
 */
function decideTestRequest(object $test, DisposalType $type = DisposalType::Disposed, array $data = [], ?Asset $asset = null): Disposal
{
    $test->actingAs($test->requester);

    return app(RequestDisposal::class)->handle($asset ?? $test->asset, $type, ['reason' => 'Beyond repair', ...$data]);
}

/**
 * The columns a decision sets, as plain values.
 *
 * @return array<string, mixed>
 */
function decideTestSnapshot(Disposal $disposal): array
{
    $fresh = $disposal->fresh();

    return [$fresh->status->value, $fresh->decision_note, $fresh->decided_by, $fresh->decided_at?->toIso8601String()];
}

beforeEach(function () {
    [$this->city, $this->away, $this->asset] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Asset::factory()->forCity($city)->broken()->create(['condition' => AssetCondition::Poor])];
    });

    $this->requester = decideTestUser($this->city, ['inventory.view-city', 'inventory.dispose']);
    $this->approver = decideTestUser($this->city, ['inventory.view-city', 'inventory.approve-disposal']);
});

test('approving a sale sells the asset and records who decided and when', function () {
    $disposal = decideTestRequest($this, DisposalType::Sold, ['price' => '300', 'currency' => 'USD', 'buyer_name' => 'Sample Buyer']);
    $tag = $this->asset->asset_tag;
    $this->actingAs($this->approver);

    $decided = app(DecideDisposal::class)->handle($disposal, true, 'Approved by committee')->fresh();
    $asset = $this->asset->fresh();

    expect($decided->status)->toBe(DisposalStatus::Approved)
        ->and($decided->decided_by)->toBe($this->approver->id)
        ->and($decided->decided_at)->not->toBeNull()
        ->and($decided->decision_note)->toBe('Approved by committee')
        ->and($decided->pending_marker)->toBeNull()
        ->and($asset->status)->toBe(AssetStatus::Sold)
        ->and($asset->asset_tag)->toBe($tag);

    $entry = Activity::query()->where('subject_type', 'inventory_asset')->sole();

    expect($entry->event)->toBe('inventory_asset.sold')
        ->and($entry->changes['status'])->toBe([AssetStatus::Broken->value, AssetStatus::Sold->value])
        ->and($entry->properties['disposal_id'])->toBe($disposal->id)
        ->and($entry->shouldNotify())->toBeFalse();
});

test('approving a disposal or a loss sets the asset to disposed', function (DisposalType $type, string $event) {
    $disposal = decideTestRequest($this, $type);
    $this->actingAs($this->approver);

    app(DecideDisposal::class)->handle($disposal, true);

    expect($this->asset->fresh()->status)->toBe(AssetStatus::Disposed)
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->sole()->event)->toBe($event);
})->with([
    'disposed' => [DisposalType::Disposed, 'inventory_asset.disposed'],
    'lost' => [DisposalType::Lost, 'inventory_asset.lost'],
]);

test('an open custody is closed with a system note when the disposal is approved', function () {
    $holder = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $it = decideTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->actingAs($it);

    $stock = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create(['condition' => AssetCondition::Fair]));
    $custody = Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($stock, HolderType::Employee, $holder->id, AssetCondition::Fair, 'With bag'));
    Activity::withoutRecording(fn () => Asset::query()->whereKey($stock->id)->update(['status' => AssetStatus::Missing->value]));

    $disposal = decideTestRequest($this, DisposalType::Lost, [], $stock->fresh());
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);

    $closed = $custody->fresh();
    $asset = $stock->fresh();

    expect($closed->returned_at)->not->toBeNull()
        ->and($closed->received_by)->toBe($this->approver->id)
        ->and($closed->condition_in)->toBe(AssetCondition::Fair)
        ->and($closed->open_marker)->toBeNull()
        ->and($closed->notes)->toBe("With bag\n".__('inventory.disposals.custody_closed_note'))
        ->and($asset->status)->toBe(AssetStatus::Disposed)
        ->and($asset->holder_type)->toBe(HolderType::Store)
        ->and($asset->employee_id)->toBeNull()
        ->and($asset->openCustody)->toBeNull()
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->where('event', 'inventory_asset.lost')->count())->toBe(1);
});

test('rejecting needs a note, keeps the asset as it is and ends the request', function () {
    $disposal = decideTestRequest($this);
    $this->actingAs($this->approver);

    foreach ([null, '', '   '] as $note) {
        expect(fn () => app(DecideDisposal::class)->handle($disposal, false, $note))
            ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_note_required'));
    }

    expect($disposal->fresh()->status)->toBe(DisposalStatus::Pending);

    $rejected = app(DecideDisposal::class)->handle($disposal, false, '  Still usable  ')->fresh();

    expect($rejected->status)->toBe(DisposalStatus::Rejected)
        ->and($rejected->decision_note)->toBe('Still usable')
        ->and($rejected->decided_by)->toBe($this->approver->id)
        ->and($rejected->pending_marker)->toBeNull()
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken)
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->count())->toBe(0);
});

test('the requester can never decide their own request, even holding every right', function () {
    $admin = decideTestUser($this->city, ['inventory.view-all', 'inventory.view-city', 'inventory.dispose', 'inventory.approve-disposal', 'inventory.manage']);
    $this->actingAs($admin);
    $disposal = app(RequestDisposal::class)->handle($this->asset, DisposalType::Disposed, ['reason' => 'Obsolete']);

    foreach ([true, false] as $approve) {
        expect(fn () => app(DecideDisposal::class)->handle($disposal, $approve, 'note'))->toThrow(AuthorizationException::class);
    }

    expect(Gate::forUser($admin)->denies('approve', $disposal))->toBeTrue()
        ->and($disposal->fresh()->status)->toBe(DisposalStatus::Pending)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('the Action itself refuses the requester even when a Gate before callback grants everything', function () {
    $admin = decideTestUser($this->city, ['inventory.view-all', 'inventory.dispose', 'inventory.approve-disposal']);
    $this->actingAs($admin);
    $disposal = app(RequestDisposal::class)->handle($this->asset, DisposalType::Disposed, ['reason' => 'Obsolete']);

    Gate::before(fn () => true);

    expect(fn () => app(DecideDisposal::class)->handle($disposal, true))->toThrow(AuthorizationException::class)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('a user without the approve right, or outside the city, gets a 403', function () {
    $disposal = decideTestRequest($this);
    $manager = decideTestUser($this->city, ['inventory.view-city', 'inventory.manage', 'inventory.dispose']);
    $foreign = decideTestUser($this->away, ['inventory.view-city', 'inventory.approve-disposal']);

    foreach ([$manager, $foreign] as $user) {
        $this->actingAs($user);

        expect(fn () => app(DecideDisposal::class)->handle($disposal, true))->toThrow(AuthorizationException::class);
    }

    expect($disposal->fresh()->status)->toBe(DisposalStatus::Pending)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('a decided request cannot be decided again, whichever way it went', function (bool $first, bool $second) {
    $disposal = decideTestRequest($this);
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, $first, 'first');
    $snapshot = decideTestSnapshot($disposal);
    $assetStatus = $this->asset->fresh()->status;
    $entries = Activity::query()->count();

    expect(fn () => app(DecideDisposal::class)->handle($disposal, $second, 'second'))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_decided'))
        ->and(decideTestSnapshot($disposal))->toBe($snapshot)
        ->and($this->asset->fresh()->status)->toBe($assetStatus)
        ->and(Activity::query()->count())->toBe($entries);
})->with([[true, true], [true, false], [false, true], [false, false]]);

test('a decided disposal is immutable and no disposal is deleted', function () {
    $disposal = decideTestRequest($this);
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);
    $decided = $disposal->fresh();

    expect(fn () => $decided->forceFill(['reason' => 'Changed afterwards'])->save())
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_decided'))
        ->and(fn () => $decided->delete())->toThrow(InvalidAssetState::class)
        ->and($disposal->fresh()->reason)->toBe('Beyond repair');
});

test('the requester is notified of the decision after commit and the decider is not', function () {
    $disposal = decideTestRequest($this);
    UserNotification::query()->delete();
    $this->actingAs($this->approver);

    app(DecideDisposal::class)->handle($disposal, false, 'Keep it');

    $row = UserNotification::query()->forUser($this->requester)->sole();
    $entry = Activity::query()->where('event', 'inventory_disposal.decided')->sole();

    expect($row->data['key'])->toBe('notifications.events.inventory_disposal.decided')
        ->and($row->module)->toBe('inventory')
        ->and($entry->properties['requested_by'])->toBe($this->requester->id)
        ->and($entry->properties['field'])->toBe('status')
        ->and(UserNotification::query()->forUser($this->approver)->count())->toBe(0);
});

test('a decision that rolls back changes nothing and notifies nobody', function () {
    $disposal = decideTestRequest($this);
    UserNotification::query()->delete();
    $entries = Activity::query()->count();
    $this->actingAs($this->approver);

    Event::listen('eloquent.updated: '.Asset::class, function (): void {
        throw new RuntimeException('Simulated failure after the activity was recorded');
    });

    expect(fn () => app(DecideDisposal::class)->handle($disposal, true))->toThrow(RuntimeException::class)
        ->and($disposal->fresh()->status)->toBe(DisposalStatus::Pending)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::Broken)
        ->and(Activity::query()->count())->toBe($entries)
        ->and(UserNotification::query()->forUser($this->requester)->count())->toBe(0);
});

test('the price is shown only to a manager of the city and to approvers', function () {
    $disposal = decideTestRequest($this, DisposalType::Sold, ['price' => '300', 'currency' => 'USD', 'buyer_name' => 'Sample Buyer']);
    $manager = decideTestUser($this->city, ['inventory.view-city', 'inventory.manage']);
    $foreignManager = decideTestUser($this->away, ['inventory.view-city', 'inventory.manage', 'inventory.dispose']);

    expect(Gate::forUser($this->approver)->allows('viewPrice', $disposal))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('viewPrice', $disposal))->toBeTrue()
        ->and(Gate::forUser($this->requester)->allows('viewPrice', $disposal))->toBeFalse()
        ->and(Gate::forUser($foreignManager)->allows('viewPrice', $disposal))->toBeFalse()
        ->and($disposal->priceFor($manager))->toBe(['amount' => '300.00', 'currency' => 'USD'])
        ->and($disposal->priceFor($this->requester))->toBeNull()
        ->and($disposal->fresh()->toArray())->not->toHaveKeys(['price', 'currency']);
});

test('the amount never reaches the activity log, at the request or at the decision', function () {
    $disposal = decideTestRequest($this, DisposalType::Sold, ['price' => '987.65', 'currency' => 'EUR', 'buyer_name' => 'Sample Buyer']);
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);

    $logged = Activity::query()->get(['changes', 'properties'])->map(fn (Activity $entry): string => json_encode([$entry->changes, $entry->properties]))->implode(' ');

    expect($logged)->not->toContain('987')->and($logged)->not->toContain('EUR');
});

test('who may see disposals follows the asset city and the dispose or approve right', function () {
    $disposal = decideTestRequest($this);
    $foreign = decideTestUser($this->away, ['inventory.view-city', 'inventory.dispose']);
    $reader = decideTestUser($this->city, ['inventory.view-city']);
    $all = decideTestUser($this->city, ['inventory.view-all', 'inventory.approve-disposal']);

    $ids = fn (User $user): array => Disposal::query()->visibleTo($user)->pluck('id')->all();

    expect($ids($this->requester))->toBe([$disposal->id])
        ->and($ids($this->approver))->toBe([$disposal->id])
        ->and($ids($all))->toBe([$disposal->id])
        ->and($ids($foreign))->toBe([])
        ->and($ids($reader))->toBe([])
        ->and(Gate::forUser($this->requester)->allows('view', $disposal))->toBeTrue()
        ->and(Gate::forUser($foreign)->allows('view', $disposal))->toBeFalse()
        ->and(Gate::forUser($reader)->allows('view', $disposal))->toBeFalse()
        ->and(Gate::forUser($reader)->allows('viewAny', Disposal::class))->toBeFalse()
        ->and(Gate::forUser($this->approver)->allows('viewAny', Disposal::class))->toBeTrue();
});

test('an asset put on a transfer while the request waited cannot be approved, and the request can still be rejected', function () {
    $stock = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());
    $disposal = decideTestRequest($this, asset: $stock);
    Activity::withoutRecording(fn () => Transfer::factory()->draft()->holding([$stock])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]));
    $this->actingAs($this->approver);

    expect(fn () => app(DecideDisposal::class)->handle($disposal, true))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_on_open_transfer'))
        ->and($disposal->fresh()->status)->toBe(DisposalStatus::Pending)
        ->and($stock->fresh()->status)->toBe(AssetStatus::InStock);

    expect(app(DecideDisposal::class)->handle($disposal, false, 'On its way to another city')->fresh()->status)->toBe(DisposalStatus::Rejected);
});

test('invariant 6: a sold or disposed asset is reached only through the approval', function () {
    $disposal = decideTestRequest($this);
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);
    $asset = $this->asset->fresh();
    $it = decideTestUser($this->city, ['inventory.view-city', 'inventory.assign', 'inventory.dispose']);
    $this->actingAs($it);

    expect(fn () => app(AssignAsset::class)->handle($asset, HolderType::Employee, Employee::factory()->create(['city_id' => $this->city->id])->id, AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.not_assignable'))
        ->and(fn () => app(ReportAssetCondition::class)->handle($asset, AssetStatus::InStock, null))
        ->toThrow(InvalidAssetState::class)
        ->and(fn () => app(RequestDisposal::class)->handle($asset, DisposalType::Disposed, ['reason' => 'Again']))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_status_not_allowed'))
        ->and($asset->fresh()->status)->toBe(AssetStatus::Disposed);
});

test('a returned custody cannot be returned again after the asset is retired', function () {
    $holder = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $it = decideTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $this->actingAs($it);
    $stock = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());
    $custody = Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($stock, HolderType::Employee, $holder->id, AssetCondition::Good));
    Activity::withoutRecording(fn () => Asset::query()->whereKey($stock->id)->update(['status' => AssetStatus::Broken->value]));

    $disposal = decideTestRequest($this, DisposalType::Disposed, [], $stock->fresh());
    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);
    $this->actingAs($it);

    expect(fn () => app(ReturnAsset::class)->handle($custody->fresh(), AssetCondition::Good))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.custody_closed'))
        ->and($stock->fresh()->status)->toBe(AssetStatus::Disposed);
});

test('an approval is refused when the asset was handed out after the request, and the request can still be rejected', function () {
    $stock = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());
    $disposal = decideTestRequest($this, DisposalType::Disposed, [], $stock);
    $it = decideTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $holder = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $this->actingAs($it);
    $custody = Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($stock, HolderType::Employee, $holder->id, AssetCondition::Good));
    $entries = Activity::query()->count();
    $this->actingAs($this->approver);

    expect(fn () => app(DecideDisposal::class)->handle($disposal, true))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_status_not_allowed'))
        ->and($disposal->fresh()->status)->toBe(DisposalStatus::Pending)
        ->and($stock->fresh()->status)->toBe(AssetStatus::InUse)
        ->and($custody->fresh()->isOpen())->toBeTrue()
        ->and(Activity::query()->count())->toBe($entries);

    expect(app(DecideDisposal::class)->handle($disposal, false, 'Handed out meanwhile')->fresh()->status)->toBe(DisposalStatus::Rejected);
});
