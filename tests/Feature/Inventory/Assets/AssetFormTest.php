<?php

use App\Models\Permission;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;

/*
| The asset create / edit page (I06 slice 1): one page for both, writing only
| through CreateAsset / UpdateAsset. City and center are fixed after creation,
| status and holder are never read from the page, and an asset outside the
| user's cities is a 404 while a visible one they may not manage is a 403.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function formUser(City $city, array $permissions = ['inventory.view-city', 'inventory.manage']): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

beforeEach(function () {
    $this->home = City::factory()->create(['slug' => 'HMS']);
    $this->away = City::factory()->create(['slug' => 'ALP']);
    $this->homeCenter = Center::factory()->create(['city_id' => $this->home->id]);
    $this->awayCenter = Center::factory()->create(['city_id' => $this->away->id]);
    $this->program = Program::factory()->create(['code' => 'ED1']);
    $this->laptops = Category::factory()->create(['name_en' => 'Laptop', 'requires_serial' => true, 'has_specs' => true]);
    $this->chairs = Category::factory()->create(['name_en' => 'Chair', 'requires_serial' => false, 'has_specs' => false]);
    $this->manager = formUser($this->home);
});

test('a manager registers an asset: in stock, held by the store, tag generated, then on its show page', function () {
    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->assertOk()
        ->set('form.category_id', (string) $this->laptops->id)
        ->set('form.brand', 'Lenovo')
        ->set('form.serial_number', 'sn-100')
        ->set('form.program_id', (string) $this->program->id)
        ->set('form.center_id', (string) $this->homeCenter->id)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->sole();
    $page->assertRedirect(route('inventory.assets.show', $asset->id));

    expect($asset->asset_tag)->toBe('HMS-ED1-0001')
        ->and($asset->status)->toBe(AssetStatus::InStock)
        ->and($asset->holder_type)->toBe(HolderType::Store)
        ->and($asset->condition)->toBe(AssetCondition::Good)
        ->and($asset->city_id)->toBe($this->home->id)
        ->and($asset->center_id)->toBe($this->homeCenter->id)
        ->and($asset->serial_number)->toBe('SN-100')
        ->and($asset->entered_at?->toDateString())->toBe(now()->toDateString());
});

test('a second submit of the same form lands on the asset the first one saved', function () {
    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->chairs->id)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->sole();

    $page->call('save')->assertRedirect(route('inventory.assets.show', $asset->id));

    expect(Asset::query()->count())->toBe(1);
});

test('the only city a manager has is preselected, and the program is optional', function () {
    Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->assertSet('form.city_id', (string) $this->home->id)
        ->set('form.category_id', (string) $this->chairs->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Asset::query()->sole()->asset_tag)->toBe('HMS-GEN-0001');
});

test('a serial number is required only when the category asks for one', function () {
    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->laptops->id)
        ->call('save')
        ->assertHasErrors(['form.serial_number']);

    expect(Asset::query()->count())->toBe(0);

    $page->set('form.category_id', (string) $this->chairs->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Asset::query()->sole()->serial_number)->toBeNull();
});

test('specs are saved only for a category that has them', function () {
    Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->laptops->id)
        ->set('form.serial_number', 'SN-1')
        ->set('form.specs.cpu', 'i5')
        ->set('form.specs.ram', '16 GB')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->chairs->id)
        ->set('form.specs.cpu', 'i7')
        ->call('save')
        ->assertHasNoErrors();

    $laptop = Asset::query()->where('category_id', $this->laptops->id)->sole();
    $chair = Asset::query()->where('category_id', $this->chairs->id)->sole();

    expect($laptop->specs)->toBe(['cpu' => 'i5', 'ram' => '16 GB'])
        ->and($chair->specs)->toBeNull();
});

test('a city IT officer forging another city on create gets 403 and nothing is written', function () {
    Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->chairs->id)
        ->set('form.city_id', (string) $this->away->id)
        ->call('save')
        ->assertForbidden();

    expect(Asset::query()->count())->toBe(0);
});

test('the create page is closed without inventory.manage', function () {
    $viewer = formUser($this->home, ['inventory.view-city']);

    Livewire::actingAs($viewer)->test('inventory::assets.form')->assertForbidden();

    $this->actingAs($viewer)->get(route('inventory.assets.create'))->assertForbidden();
    $this->actingAs($this->manager)->get(route('inventory.assets.create'))->assertOk();
});

test('an edit updates the editable fields, including price and currency', function () {
    $asset = Asset::factory()->forCity($this->home)->create([
        'category_id' => $this->chairs->id, 'brand' => 'Old', 'purchase_price' => '100.00', 'currency' => 'USD',
    ]);

    Livewire::actingAs($this->manager)->test('inventory::assets.form', ['asset' => $asset->id])
        ->assertOk()
        ->assertSet('form.brand', 'Old')
        ->assertSet('form.purchase_price', '100.00')
        ->set('form.brand', 'New')
        ->set('form.condition', AssetCondition::Poor->value)
        ->set('form.purchase_price', '250')
        ->set('form.currency', 'EUR')
        ->set('form.notes', 'Scratched')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('inventory.assets.show', $asset->id));

    $fresh = Asset::query()->findOrFail($asset->id);

    expect($fresh->brand)->toBe('New')
        ->and($fresh->condition)->toBe(AssetCondition::Poor)
        ->and($fresh->notes)->toBe('Scratched')
        ->and($fresh->purchasePriceFor($this->manager))->toBe(['amount' => '250.00', 'currency' => 'EUR']);
});

test('an edit cannot move the asset or change its status, even with forged properties', function () {
    $asset = Asset::factory()->forCity($this->home)->inStock()->create(['category_id' => $this->chairs->id, 'asset_tag' => 'KEEP-0001']);

    Livewire::actingAs($this->manager)->test('inventory::assets.form', ['asset' => $asset->id])
        ->set('form.city_id', (string) $this->away->id)
        ->set('form.center_id', (string) $this->awayCenter->id)
        ->set('form.status', AssetStatus::Missing->value)
        ->set('form.holder_type', HolderType::Department->value)
        ->set('form.asset_tag', 'FORGED-1')
        ->set('form.brand', 'Edited')
        ->call('save')
        ->assertHasNoErrors();

    $fresh = Asset::query()->findOrFail($asset->id);

    expect($fresh->brand)->toBe('Edited')
        ->and($fresh->city_id)->toBe($this->home->id)
        ->and($fresh->center_id)->toBeNull()
        ->and($fresh->status)->toBe(AssetStatus::InStock)
        ->and($fresh->holder_type)->toBe(HolderType::Store)
        ->and($fresh->asset_tag)->toBe('KEEP-0001');
});

test('editing an asset in another city is a 404; a visible asset the user may not manage is a 403', function () {
    $foreign = Asset::factory()->forCity($this->away)->create();
    $own = Asset::factory()->forCity($this->home)->create();
    $viewer = formUser($this->home, ['inventory.view-city']);

    Livewire::actingAs($this->manager)->test('inventory::assets.form', ['asset' => $foreign->id])->assertNotFound();
    Livewire::actingAs($viewer)->test('inventory::assets.form', ['asset' => $own->id])->assertForbidden();

    $this->actingAs($this->manager)->get(route('inventory.assets.edit', $foreign->id))->assertNotFound();
    $this->actingAs($viewer)->get(route('inventory.assets.edit', $own->id))->assertForbidden();
    $this->actingAs($this->manager)->get(route('inventory.assets.edit', $own->id))->assertOk();
});

test('a duplicate serial number is a field error that names the other asset, and creates nothing', function () {
    $existing = Asset::factory()->forCity($this->home)->create(['serial_number' => 'DUP-1']);

    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->laptops->id)
        ->set('form.serial_number', 'dup-1')
        ->call('save')
        ->assertHasErrors(['form.serial_number'])
        ->assertNoRedirect()
        ->assertSet('duplicateAssetId', $existing->id);

    expect(Asset::query()->count())->toBe(1);

    $page->set('form.serial_number', 'DUP-2')->call('save')->assertHasNoErrors();

    expect(Asset::query()->count())->toBe(2);
});

test('the duplicate serial error links to the other asset only when the user can see it', function () {
    $visible = Asset::factory()->forCity($this->home)->create(['serial_number' => 'DUP-1']);
    $hidden = Asset::factory()->forCity($this->away)->create(['serial_number' => 'DUP-2']);

    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->laptops->id)
        ->set('form.serial_number', 'DUP-1')
        ->call('save')
        ->assertHasErrors(['form.serial_number'])
        ->assertSeeHtml('data-test="duplicate-serial-link"')
        ->assertSeeHtml('href="'.route('inventory.assets.show', $visible->id).'"');

    $page->set('form.serial_number', 'DUP-2')
        ->call('save')
        ->assertHasErrors(['form.serial_number'])
        ->assertSet('duplicateAssetId', $hidden->id)
        ->assertDontSeeHtml('data-test="duplicate-serial-link"')
        ->assertDontSeeHtml(route('inventory.assets.show', $hidden->id));
});

test('a currency is required with a price, and the price must be a number of at least zero', function () {
    $page = Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->chairs->id)
        ->set('form.purchase_price', '50')
        ->call('save')
        ->assertHasErrors(['form.currency']);

    $page->set('form.currency', 'USD')->set('form.purchase_price', '-1')
        ->call('save')
        ->assertHasErrors(['form.purchase_price']);

    expect(Asset::query()->count())->toBe(0);

    $page->set('form.purchase_price', '50')->call('save')->assertHasNoErrors();

    expect(Asset::query()->sole()->purchasePriceFor($this->manager))->toBe(['amount' => '50.00', 'currency' => 'USD']);
});

test('a center of another city, a future purchase date and a program without a code are refused', function () {
    $noCode = Program::factory()->create(['code' => null]);

    Livewire::actingAs($this->manager)->test('inventory::assets.form')
        ->set('form.category_id', (string) $this->chairs->id)
        ->set('form.center_id', (string) $this->awayCenter->id)
        ->set('form.purchased_at', now()->addDays(3)->toDateString())
        ->set('form.program_id', (string) $noCode->id)
        ->call('save')
        ->assertHasErrors(['form.center_id', 'form.purchased_at', 'form.program_id']);

    expect(Asset::query()->count())->toBe(0);
});

test('changing the city clears the chosen center', function () {
    $both = formUser($this->home, ['inventory.view-city', 'inventory.manage', 'inventory.view-all']);

    Livewire::actingAs($both)->test('inventory::assets.form')
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.center_id', (string) $this->homeCenter->id)
        ->set('form.city_id', (string) $this->away->id)
        ->assertSet('form.center_id', '');
});
