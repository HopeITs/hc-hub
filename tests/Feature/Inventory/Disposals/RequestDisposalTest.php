<?php

use App\Models\Activity;
use App\Models\Media;
use App\Models\Permission;
use App\Models\UserNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Disposals\DecideDisposal;
use Modules\Inventory\Actions\Disposals\RequestDisposal;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\DisposalFiles;

/*
| RequestDisposal (I13, contracts §5, §6.3, §8): an asset in stock, broken or
| missing gets a pending disposal request; the asset does not change; the
| approvers of its city hear about it after commit, the requester does not.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function requestTestUser(City $city, array $permissions): User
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
 * @param  array<string, mixed>  $data
 */
function requestTestDisposal(Asset $asset, DisposalType $type = DisposalType::Disposed, array $data = []): Disposal
{
    return app(RequestDisposal::class)->handle($asset, $type, ['reason' => 'Beyond repair', ...$data]);
}

beforeEach(function () {
    Storage::fake('local');

    [$this->city, $this->away, $this->asset, $this->buyer] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Asset::factory()->forCity($city)->inStock()->create(), Employee::factory()->create(['city_id' => $city->id])];
    });

    $this->requester = requestTestUser($this->city, ['inventory.view-city', 'inventory.dispose']);
    $this->approver = requestTestUser($this->city, ['inventory.view-city', 'inventory.approve-disposal']);
    $this->farApprover = requestTestUser($this->away, ['inventory.view-city', 'inventory.approve-disposal']);
    $this->actingAs($this->requester);
});

test('an asset in stock, broken or missing gets a pending request and its status does not change', function (AssetStatus $status) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->create(['status' => $status]));

    $disposal = requestTestDisposal($asset, DisposalType::Lost);
    $fresh = $disposal->fresh();

    expect($fresh->status)->toBe(DisposalStatus::Pending)
        ->and($fresh->type)->toBe(DisposalType::Lost)
        ->and($fresh->asset_id)->toBe($asset->id)
        ->and($fresh->requested_by)->toBe($this->requester->id)
        ->and($fresh->reason)->toBe('Beyond repair')
        ->and($fresh->decided_by)->toBeNull()
        ->and($fresh->decided_at)->toBeNull()
        ->and($fresh->pending_marker)->toBe(Disposal::PENDING)
        ->and($asset->fresh()->status)->toBe($status);
})->with([AssetStatus::InStock, AssetStatus::Broken, AssetStatus::Missing]);

test('an asset in use, disposed or sold is refused and nothing is written', function (AssetStatus $status) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->create(['status' => $status]));

    expect(fn () => requestTestDisposal($asset))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_status_not_allowed'))
        ->and(Disposal::query()->count())->toBe(0)
        ->and(Activity::query()->where('subject_type', 'inventory_disposal')->count())->toBe(0)
        ->and($asset->fresh()->status)->toBe($status);
})->with([AssetStatus::InUse, AssetStatus::Disposed, AssetStatus::Sold]);

test('an asset on a draft or in-transit transfer is refused, and one whose transfer was cancelled is not', function () {
    [$onDraft, $moving, $wasCancelled] = Activity::withoutRecording(function (): array {
        [$onDraft, $moving, $wasCancelled] = Asset::factory()->forCity($this->city)->inStock()->count(3)->create()->all();
        Transfer::factory()->draft()->holding([$onDraft])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]);
        Transfer::factory()->inTransit()->holding([$moving])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]);
        Transfer::factory()->cancelled()->holding([$wasCancelled])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]);

        return [$onDraft, $moving, $wasCancelled];
    });

    expect(fn () => requestTestDisposal($onDraft))->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_on_open_transfer'))
        ->and(fn () => requestTestDisposal($moving))->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_on_open_transfer'))
        ->and(Disposal::query()->count())->toBe(0)
        ->and(requestTestDisposal($wasCancelled)->status)->toBe(DisposalStatus::Pending);
});

test('a second pending request for the same asset is refused, and a rejected one does not block a new request', function () {
    $first = requestTestDisposal($this->asset);

    expect(fn () => requestTestDisposal($this->asset, DisposalType::Lost))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_already_pending'))
        ->and(Disposal::query()->count())->toBe(1);

    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($first, false, 'Still needed');

    $this->actingAs($this->requester);

    expect(requestTestDisposal($this->asset->fresh())->status)->toBe(DisposalStatus::Pending)
        ->and(Disposal::query()->count())->toBe(2);
});

test('the database itself refuses a second pending request for one asset', function () {
    requestTestDisposal($this->asset);

    expect(fn () => Disposal::factory()->pending()->create(['asset_id' => $this->asset->id]))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(Disposal::factory()->approved()->create(['asset_id' => $this->asset->id])->pending_marker)->toBeNull();
});

test('a sale needs a price, a currency and a buyer, an employee or a name', function () {
    $employeeSale = requestTestDisposal($this->asset, DisposalType::Sold, ['price' => '450', 'currency' => 'usd', 'buyer_employee_id' => $this->buyer->id])->fresh();

    expect($employeeSale->price)->toBe('450.00')
        ->and($employeeSale->currency)->toBe('USD')
        ->and($employeeSale->buyer_employee_id)->toBe($this->buyer->id)
        ->and($employeeSale->buyer_name)->toBeNull();

    $other = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());
    $nameSale = requestTestDisposal($other, DisposalType::Sold, ['price' => '12.5', 'currency' => 'SYP', 'buyer_name' => '  Sample Trading Co.  '])->fresh();

    expect($nameSale->price)->toBe('12.50')
        ->and($nameSale->buyer_name)->toBe('Sample Trading Co.')
        ->and($nameSale->buyer_employee_id)->toBeNull();
});

test('a sale with a broken price, currency or buyer is refused', function (array $data) {
    $sale = ['price' => '100', 'currency' => 'USD', 'buyer_name' => 'Sample Buyer'];

    expect(fn () => requestTestDisposal($this->asset, DisposalType::Sold, [...$sale, ...$data]))
        ->toThrow(InvalidAssetState::class)
        ->and(Disposal::query()->count())->toBe(0);
})->with([
    'no price' => [['price' => null]],
    'zero price' => [['price' => '0']],
    'negative price' => [['price' => '-5']],
    'three decimals' => [['price' => '10.123']],
    'not a number' => [['price' => 'abc']],
    'no currency' => [['currency' => null]],
    'unknown currency' => [['currency' => 'XYZ']],
    'no buyer' => [['buyer_name' => '  ']],
    'both buyers' => [['buyer_employee_id' => 999999999]],
]);

test('a buyer that is no employee is refused', function () {
    expect(fn () => requestTestDisposal($this->asset, DisposalType::Sold, ['price' => '5', 'currency' => 'USD', 'buyer_employee_id' => 999999999]))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_buyer_unavailable'));
});

test('a price, currency or buyer on a disposal or a loss is refused', function (DisposalType $type, array $data) {
    expect(fn () => requestTestDisposal($this->asset, $type, $data))->toThrow(InvalidAssetState::class)
        ->and(Disposal::query()->count())->toBe(0);
})->with([
    'disposed with price' => [DisposalType::Disposed, ['price' => '10', 'currency' => 'USD']],
    'lost with price' => [DisposalType::Lost, ['price' => '10', 'currency' => 'USD']],
    'disposed with currency only' => [DisposalType::Disposed, ['currency' => 'USD']],
    'lost with a buyer name' => [DisposalType::Lost, ['buyer_name' => 'Someone']],
]);

test('the reason is required and stored trimmed', function () {
    foreach (['', '   ', null] as $reason) {
        expect(fn () => app(RequestDisposal::class)->handle($this->asset, DisposalType::Disposed, ['reason' => $reason]))
            ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_reason_required'));
    }

    expect(Disposal::query()->count())->toBe(0)
        ->and(requestTestDisposal($this->asset, DisposalType::Disposed, ['reason' => '  Screen cracked  '])->fresh()->reason)->toBe('Screen cracked');
});

test('a user without the dispose permission, or in another city, gets a 403', function () {
    $plain = requestTestUser($this->city, ['inventory.view-city', 'inventory.manage']);
    $foreign = requestTestUser($this->away, ['inventory.view-city', 'inventory.dispose']);

    foreach ([$plain, $foreign] as $user) {
        $this->actingAs($user);

        expect(fn () => requestTestDisposal($this->asset))->toThrow(AuthorizationException::class);
    }

    expect(Disposal::query()->count())->toBe(0);
});

test('the request is logged once with the price kept out of the log, and the asset gets no entry', function () {
    $disposal = requestTestDisposal($this->asset, DisposalType::Sold, ['price' => '450.75', 'currency' => 'USD', 'buyer_name' => 'Sample Buyer']);

    $activity = Activity::query()->where('subject_type', 'inventory_disposal')->sole();

    expect($activity->event)->toBe('inventory_disposal.requested')
        ->and($activity->subject_id)->toBe($disposal->id)
        ->and($activity->actor_id)->toBe($this->requester->id)
        ->and($activity->label())->toBe($this->asset->asset_tag)
        ->and($activity->properties['requested_by'])->toBe($this->requester->id)
        ->and($activity->properties['city_id'])->toBe($this->city->id)
        ->and($activity->properties['has_price'])->toBeTrue()
        ->and($activity->shouldNotify())->toBeTrue()
        ->and(json_encode([$activity->properties, $activity->changes]))->not->toContain('450')
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->count())->toBe(0);
});

test('the approvers of the asset city are notified after commit, the requester and other cities are not', function () {
    $both = requestTestUser($this->city, ['inventory.view-city', 'inventory.dispose', 'inventory.approve-disposal']);
    $this->actingAs($both);

    requestTestDisposal($this->asset);

    $row = UserNotification::query()->forUser($this->approver)->sole();

    expect($row->data['key'])->toBe('notifications.events.inventory_disposal.requested')
        ->and($row->module)->toBe('inventory')
        ->and(UserNotification::query()->forUser($both)->count())->toBe(0)
        ->and(UserNotification::query()->forUser($this->farApprover)->count())->toBe(0)
        ->and(UserNotification::query()->forUser($this->requester)->count())->toBe(0);
});

test('a request that rolls back notifies nobody and writes nothing', function () {
    Event::listen('eloquent.created: '.Disposal::class, function (): void {
        throw new RuntimeException('Simulated failure after the activity was recorded');
    });

    expect(fn () => requestTestDisposal($this->asset))->toThrow(RuntimeException::class)
        ->and(Disposal::query()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe(0)
        ->and(UserNotification::query()->forUser($this->approver)->count())->toBe(0);
});

test('a document is stored encrypted on a pending disposal and can be removed', function () {
    $disposal = requestTestDisposal($this->asset);

    $media = app(DisposalFiles::class)->attach($disposal, $this->requester, validUpload('minutes.pdf'));

    expect($media->mediable_type)->toBe('inventory_disposal')
        ->and($media->mediable_id)->toBe($disposal->id)
        ->and($media->original_name)->toBe('minutes.pdf')
        ->and($media->encryption_key_id)->not->toBeNull()
        ->and($media->uploaded_by)->toBe($this->requester->id)
        ->and($media->path)->toStartWith('media/inventory/disposals/'.$disposal->id.'/');

    Storage::disk('local')->assertExists($media->path);
    expect(Storage::disk('local')->get($media->path))->not->toContain('%PDF')
        ->and($disposal->files()->count())->toBe(1);

    app(DisposalFiles::class)->remove($disposal, $this->requester, $media->id);

    Storage::disk('local')->assertMissing($media->path);
    expect(Media::query()->count())->toBe(0);
});

test('a document cannot be attached or removed once the disposal is decided', function () {
    $disposal = requestTestDisposal($this->asset);
    $media = app(DisposalFiles::class)->attach($disposal, $this->requester, validUpload('receipt.pdf'));

    $this->actingAs($this->approver);
    app(DecideDisposal::class)->handle($disposal, true);
    $this->actingAs($this->requester);

    expect(fn () => app(DisposalFiles::class)->attach($disposal->fresh(), $this->requester, validUpload('late.pdf')))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_decided'))
        ->and(fn () => app(DisposalFiles::class)->remove($disposal->fresh(), $this->requester, $media->id))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.disposal_decided'))
        ->and(Media::query()->count())->toBe(1);
});

test('a user without the right to request cannot attach, remove or touch another disposal files', function () {
    $disposal = requestTestDisposal($this->asset);
    $media = app(DisposalFiles::class)->attach($disposal, $this->requester, validUpload('receipt.pdf'));
    $foreign = requestTestUser($this->away, ['inventory.view-city', 'inventory.dispose']);
    $reader = requestTestUser($this->city, ['inventory.view-city']);

    foreach ([$foreign, $reader, $this->approver] as $user) {
        expect(fn () => app(DisposalFiles::class)->attach($disposal, $user, validUpload('x.pdf')))->toThrow(AuthorizationException::class)
            ->and(fn () => app(DisposalFiles::class)->remove($disposal, $user, $media->id))->toThrow(AuthorizationException::class);
    }

    $otherAsset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inStock()->create());
    $other = requestTestDisposal($otherAsset);

    expect(fn () => app(DisposalFiles::class)->remove($other, $this->requester, $media->id))
        ->toThrow(ModelNotFoundException::class)
        ->and(Media::query()->count())->toBe(1);
});

test('invariant 6: nothing in the module sets sold or disposed but the approval', function () {
    $hits = collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('modules/Inventory'), FilesystemIterator::SKIP_DOTS)))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php' && ! str_contains($file->getPathname(), 'database'))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/[\'"]status[\'"]\s*=>[^\n]*AssetStatus::(Sold|Disposed)/', (string) file_get_contents($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1)))
        ->values()->all();

    expect($hits)->toBe(['modules/Inventory/Actions/Disposals/DecideDisposal.php']);
});
