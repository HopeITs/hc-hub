<?php

use App\Enums\MediaCollection;
use App\Models\Media;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\UpdateAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AssetFiles;

/*
| The asset show page (I06 slice 2): scope (a foreign asset is a 404), the
| price only for a manager, tabs checked against a list, files stored
| encrypted and served only after the asset's own checks (photos to anyone
| who may view it, documents only to a manager), and the activity tab in the
| reader's language.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function showUser(City $city, array $permissions): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

/**
 * Store a file on the asset through the Support class, as its manager.
 */
function showStoreFile(Asset $asset, User $actor, MediaCollection $collection, string $name): Media
{
    app(AssetFiles::class)->attach($asset, $actor, $collection, validUpload($name));

    return $asset->files()->where('original_name', $name)->firstOrFail();
}

beforeEach(function () {
    Storage::fake('local');

    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->homeCenter = Center::factory()->create(['city_id' => $this->home->id]);
    $this->category = Category::factory()->create(['name_en' => 'Laptop', 'name_ar' => 'حاسوب محمول', 'has_specs' => true]);

    $this->asset = Asset::factory()->forCity($this->home)->inStock()->create([
        'category_id' => $this->category->id, 'center_id' => $this->homeCenter->id, 'asset_tag' => 'HMS-GEN-0001',
        'brand' => 'Dell', 'model' => 'Latitude', 'serial_number' => 'SN-SHOW-1', 'invoice_number' => 'INV-77',
        'purchase_price' => '120.50', 'currency' => 'USD', 'specs' => ['cpu' => 'i7', 'ram' => '16 GB'],
    ]);
    $this->foreign = Asset::factory()->forCity($this->away)->inStock()->create();

    $this->viewer = showUser($this->home, ['inventory.view-city']);
    $this->manager = showUser($this->home, ['inventory.view-city', 'inventory.manage']);
});

test('an asset of another city is a 404, on the route and in the component', function () {
    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->foreign->id])->assertNotFound();
    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => 999999])->assertNotFound();

    $this->actingAs($this->viewer)->get(route('inventory.assets.show', $this->foreign->id))->assertNotFound();
    $this->actingAs($this->viewer)->get(route('inventory.assets.show', $this->asset->id))->assertOk()->assertSee('HMS-GEN-0001');
});

test('a user without any inventory right gets nothing', function () {
    $nobody = showUser($this->home, []);

    $this->actingAs($nobody)->get(route('inventory.assets.show', $this->asset->id))->assertNotFound();
});

test('a view-own holder opens the device they hold, and no other', function () {
    $holder = showUser($this->home, ['inventory.view-own']);
    $held = Asset::factory()->forCity($this->away)->inUse(Employee::query()->findOrFail($holder->employee_id))->create(['asset_tag' => 'HELD-0001']);

    $this->actingAs($holder)->get(route('inventory.assets.show', $held->id))->assertOk()->assertSee('HELD-0001');
    $this->actingAs($holder)->get(route('inventory.assets.show', $this->asset->id))->assertNotFound();
});

test('the price row shows only to someone who may manage the asset', function () {
    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertOk()
        ->assertSee('INV-77')
        ->assertDontSeeHtml('data-test="price-row"')
        ->assertDontSee('120.50');

    Livewire::actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSeeHtml('data-test="price-row"')
        ->assertSee('120.50');
});

test('the details tab lists the specs of a category that has them', function () {
    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSee('i7')
        ->assertSee('16 GB')
        ->assertSee('Dell')
        ->assertSee('Laptop');
});

test('an unknown tab shows the details tab, a known one is kept', function () {
    Livewire::withQueryParams(['tab' => 'nonsense'])->actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSet('tab', 'details');

    Livewire::withQueryParams(['tab' => 'files'])->actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSet('tab', 'files');

    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->set('tab', 'nonsense')
        ->assertSet('tab', 'details');
});

test('every tab renders', function (string $tab) {
    Livewire::withQueryParams(['tab' => $tab])->actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertOk()
        ->assertSet('tab', $tab);
})->with(['details', 'custody', 'notes', 'files', 'activity']);

test('Edit shows only to a user who can update the asset', function () {
    Livewire::actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSeeHtml('data-test="edit-asset"');

    Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertDontSeeHtml('data-test="edit-asset"');
});

test('an upload is stored for the asset, encrypted on disk', function () {
    Livewire::actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->set('tab', 'files')
        ->set('upload', validUpload('invoice.pdf'))
        ->set('uploadKind', 'document')
        ->call('uploadFile')
        ->assertHasNoErrors()
        ->assertSet('upload', null);

    $media = Media::query()->sole();

    expect($media->mediable_type)->toBe('inventory_asset')
        ->and($media->mediable_id)->toBe($this->asset->id)
        ->and($media->collection)->toBe(MediaCollection::Other)
        ->and($media->original_name)->toBe('invoice.pdf')
        ->and($media->encryption_key_id)->not->toBeNull()
        ->and($media->uploaded_by)->toBe($this->manager->id)
        ->and($media->path)->toStartWith('media/inventory/assets/');

    Storage::disk('local')->assertExists($media->path);
    expect(Storage::disk('local')->get($media->path))->not->toContain('%PDF');
    expect($this->asset->files()->count())->toBe(1);
});

test('a photo goes to the photo collection, and a document type is refused as a photo', function () {
    $page = Livewire::actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->set('tab', 'files')
        ->set('uploadKind', 'photo')
        ->set('upload', validUpload('scan.pdf'))
        ->call('uploadFile')
        ->assertHasErrors(['upload']);

    expect(Media::query()->count())->toBe(0);

    $page->set('upload', validUpload('front.png'))->call('uploadFile')->assertHasNoErrors();

    expect(Media::query()->sole()->collection)->toBe(MediaCollection::Photo);
});

test('upload and remove are 403 without manage', function () {
    $media = showStoreFile($this->asset, $this->manager, MediaCollection::Photo, 'front.png');
    $page = fn () => Livewire::actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id]);

    $page()->set('upload', validUpload('invoice.pdf'))->set('uploadKind', 'document')->call('uploadFile')->assertForbidden();
    $page()->call('removeFile', $media->id)->assertForbidden();

    expect(Media::query()->count())->toBe(1);
});

test('a manager removes a file, and a media id of another asset is a 404', function () {
    $other = Asset::factory()->forCity($this->home)->inStock()->create();
    $mine = showStoreFile($this->asset, $this->manager, MediaCollection::Photo, 'mine.png');
    $theirs = showStoreFile($other, $this->manager, MediaCollection::Photo, 'theirs.png');
    $page = fn () => Livewire::actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id]);

    $page()->call('removeFile', $theirs->id)->assertNotFound();
    expect(Media::query()->count())->toBe(2);

    $path = $mine->path;
    $page()->call('removeFile', $mine->id)->assertHasNoErrors();

    expect(Media::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(Media::query()->whereKey($theirs->id)->exists())->toBeTrue();
    Storage::disk('local')->assertMissing($path);
});

test('a viewer of the asset downloads a photo, and it comes back decrypted', function () {
    $photo = showStoreFile($this->asset, $this->manager, MediaCollection::Photo, 'front.png');

    $response = $this->actingAs($this->viewer)->get(route('inventory.assets.files.download', [$this->asset->id, $photo->id]))->assertOk();

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(str_starts_with($response->streamedContent(), "\x89PNG"))->toBeTrue();
});

test('a user outside the asset\'s scope gets 404 on its file', function () {
    $photo = showStoreFile($this->asset, $this->manager, MediaCollection::Photo, 'front.png');
    $outsider = showUser($this->away, ['inventory.view-city']);

    $this->actingAs($outsider)->get(route('inventory.assets.files.download', [$this->asset->id, $photo->id]))->assertNotFound();
});

test('a document downloads only for someone who may manage the asset', function () {
    $document = showStoreFile($this->asset, $this->manager, MediaCollection::Other, 'invoice.pdf');
    $url = route('inventory.assets.files.download', [$this->asset->id, $document->id]);

    $this->actingAs($this->viewer)->get($url)->assertForbidden();
    $this->actingAs($this->manager)->get($url)->assertOk();
});

test('a media id of another asset, or of another owner, is a 404', function () {
    $other = Asset::factory()->forCity($this->home)->inStock()->create();
    $theirs = showStoreFile($other, $this->manager, MediaCollection::Photo, 'theirs.png');
    $stranger = Media::factory()->inCollection(MediaCollection::Photo)->create();

    $this->actingAs($this->manager)->get(route('inventory.assets.files.download', [$this->asset->id, $theirs->id]))->assertNotFound();
    $this->actingAs($this->manager)->get(route('inventory.assets.files.download', [$this->asset->id, $stranger->id]))->assertNotFound();
});

test('the files tab lists photos to a viewer and documents only to a manager', function () {
    showStoreFile($this->asset, $this->manager, MediaCollection::Photo, 'front.png');
    showStoreFile($this->asset, $this->manager, MediaCollection::Other, 'invoice.pdf');

    Livewire::withQueryParams(['tab' => 'files'])->actingAs($this->viewer)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSee('front.png')
        ->assertDontSee('invoice.pdf')
        ->assertDontSeeHtml('data-test="upload-file"');

    Livewire::withQueryParams(['tab' => 'files'])->actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSee('front.png')
        ->assertSee('invoice.pdf')
        ->assertSeeHtml('data-test="upload-file"');
});

test('the activity tab names changed values in Arabic, with no raw key and no bare id', function () {
    $newCategory = Category::factory()->create(['name_en' => 'Printer', 'name_ar' => 'طابعة']);

    $this->actingAs($this->manager);
    app(UpdateAsset::class)->handle($this->asset, ['condition' => AssetCondition::Poor->value, 'category_id' => $newCategory->id]);

    app()->setLocale('ar');

    Livewire::withQueryParams(['tab' => 'activity'])->actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])
        ->assertSee(AssetCondition::Poor->label())
        ->assertSee(AssetCondition::Good->label())
        ->assertSee('طابعة')
        ->assertSee('حاسوب محمول')
        ->assertDontSee('enums.')
        ->assertDontSee('notifications.events')
        ->assertDontSee('activity.fields');
});

test('the files tab reads the same number of queries for one file and for eight', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        Livewire::withQueryParams(['tab' => 'files'])->actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id]);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::withQueryParams(['tab' => 'files'])->actingAs($this->manager)->test('inventory::assets.show', ['asset' => $this->asset->id])->assertOk();

        return $queries;
    };

    Media::factory()->inCollection(MediaCollection::Photo)->create(['mediable_type' => 'inventory_asset', 'mediable_id' => $this->asset->id]);
    $few = $countQueries();

    foreach (range(1, 7) as $index) {
        Media::factory()->inCollection($index % 2 === 0 ? MediaCollection::Photo : MediaCollection::Other)->create(['mediable_type' => 'inventory_asset', 'mediable_id' => $this->asset->id]);
    }

    expect($countQueries())->toBe($few);
});

test('a register row links to the show page, before the edit pencil', function () {
    $admin = showUser($this->home, ['inventory.view-all', 'inventory.manage']);

    Livewire::actingAs($admin)->test('inventory::assets.index')
        ->assertSeeHtml('data-test="view-asset"')
        ->assertSeeHtml('href="'.route('inventory.assets.show', $this->asset->id).'"');
});
