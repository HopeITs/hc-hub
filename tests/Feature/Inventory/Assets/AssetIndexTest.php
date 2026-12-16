<?php

use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;

/*
| The asset register (I05): who may open it, that the city scope holds even
| against a forced query string, that every filter and the search only narrow
| the list, that retired assets stay out until asked for, that the CSV is the
| filtered list (with the price only for a manager, only where they manage),
| and that a page of 25 reads a flat number of queries.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function registerViewer(City $city, array $permissions): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

/**
 * The CSV the component streams, as rows of cells keyed by heading.
 *
 * @return list<array<string, string>>
 */
function registerCsvRows(Testable $component): array
{
    ob_start();
    $component->instance()->exportCsv()->sendContent();
    $csv = ltrim((string) ob_get_clean(), "\xEF\xBB\xBF");

    $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv), fn (string $line): bool => trim($line) !== '')));
    $headings = array_shift($lines);

    return array_map(fn (array $line): array => array_combine($headings, $line), $lines);
}

beforeEach(function () {
    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->homeCenter = Center::factory()->create(['city_id' => $this->home->id]);
    $this->awayCenter = Center::factory()->create(['city_id' => $this->away->id]);
    $this->education = Program::factory()->create();
    $this->health = Program::factory()->create();
    $this->laptops = Category::factory()->create(['group' => CategoryGroup::It, 'name_en' => 'Laptop', 'name_ar' => 'حاسوب محمول']);
    $this->routers = Category::factory()->create(['group' => CategoryGroup::Network, 'name_en' => 'Router', 'name_ar' => 'موجّه']);

    $this->laptop = Asset::factory()->forCity($this->home)->inUse()->create([
        'asset_tag' => 'HOME-LAPTOP', 'category_id' => $this->laptops->id, 'center_id' => $this->homeCenter->id,
        'program_id' => $this->education->id, 'serial_number' => 'SN-ALPHA-1', 'brand' => 'Dell', 'model' => 'Latitude',
    ]);
    $this->router = Asset::factory()->forCity($this->home)->broken()->create([
        'asset_tag' => 'HOME-ROUTER', 'category_id' => $this->routers->id, 'program_id' => $this->health->id,
    ]);
    $this->awayLaptop = Asset::factory()->forCity($this->away)->inStock()->create([
        'asset_tag' => 'AWAY-LAPTOP', 'category_id' => $this->laptops->id, 'center_id' => $this->awayCenter->id,
    ]);
    $this->retired = Asset::factory()->forCity($this->home)->sold()->create([
        'asset_tag' => 'HOME-RETIRED', 'category_id' => $this->laptops->id,
    ]);

    $this->admin = registerViewer($this->home, ['inventory.view-all']);
});

test('a user with no view-all or view-city right gets 403', function (array $permissions) {
    $user = registerViewer($this->home, $permissions);

    Livewire::actingAs($user)->test('inventory::assets.index')->assertForbidden();

    $this->actingAs($user)->get(route('inventory.assets.index'))->assertForbidden();
})->with([
    'no permission' => [[]],
    'view-own only' => [['inventory.view-own']],
]);

test('a city IT officer sees their own city only, also with another city forced in the query string', function () {
    $user = registerViewer($this->home, ['inventory.view-city']);

    Livewire::actingAs($user)->test('inventory::assets.index')
        ->assertOk()
        ->assertSee('HOME-LAPTOP')
        ->assertDontSee('AWAY-LAPTOP');

    Livewire::actingAs($user)->withQueryParams(['city' => (string) $this->away->id])->test('inventory::assets.index')
        ->assertSet('city', '')
        ->assertSee('HOME-LAPTOP')
        ->assertDontSee('AWAY-LAPTOP');
});

test('a user with view-all sees every city and may narrow to one', function () {
    Livewire::actingAs($this->admin)->test('inventory::assets.index')
        ->assertSee('HOME-LAPTOP')
        ->assertSee('AWAY-LAPTOP')
        ->set('city', (string) $this->away->id)
        ->assertSee('AWAY-LAPTOP')
        ->assertDontSee('HOME-LAPTOP');
});

test('each filter narrows the list', function () {
    $page = Livewire::actingAs($this->admin)->test('inventory::assets.index');

    $page->set('city', (string) $this->home->id)
        ->assertSee('HOME-ROUTER')->assertDontSee('AWAY-LAPTOP')
        ->set('center', (string) $this->homeCenter->id)
        ->assertSee('HOME-LAPTOP')->assertDontSee('HOME-ROUTER')
        ->call('clearFilters')
        ->set('program', (string) $this->health->id)
        ->assertSee('HOME-ROUTER')->assertDontSee('HOME-LAPTOP')
        ->call('clearFilters')
        ->set('group', CategoryGroup::Network->value)
        ->assertSee('HOME-ROUTER')->assertDontSee('HOME-LAPTOP')
        ->call('clearFilters')
        ->set('category', (string) $this->laptops->id)
        ->assertSee('HOME-LAPTOP')->assertSee('AWAY-LAPTOP')->assertDontSee('HOME-ROUTER')
        ->call('clearFilters')
        ->set('status', 'broken')
        ->assertSee('HOME-ROUTER')->assertDontSee('HOME-LAPTOP')
        ->call('clearFilters')
        ->set('holder', 'store')
        ->assertSee('AWAY-LAPTOP')->assertSee('HOME-ROUTER')->assertDontSee('HOME-LAPTOP');
});

test('changing the city clears a center of another city', function () {
    Livewire::actingAs($this->admin)->test('inventory::assets.index')
        ->set('city', (string) $this->home->id)
        ->set('center', (string) $this->homeCenter->id)
        ->set('city', (string) $this->away->id)
        ->assertSet('center', '');
});

test('the search finds an asset by serial number and by tag', function () {
    Livewire::actingAs($this->admin)->test('inventory::assets.index')
        ->set('search', 'sn-alpha')
        ->assertSee('HOME-LAPTOP')->assertDontSee('HOME-ROUTER')
        ->set('search', 'AWAY-LAP')
        ->assertSee('AWAY-LAPTOP')->assertDontSee('HOME-LAPTOP');
});

test('retired assets stay hidden until the toggle is on, and a forced retired status is dropped', function () {
    Livewire::actingAs($this->admin)->test('inventory::assets.index')
        ->assertDontSee('HOME-RETIRED')
        ->set('retired', true)
        ->assertSee('HOME-RETIRED')
        ->set('status', 'sold')
        ->assertSee('HOME-RETIRED')->assertDontSee('HOME-LAPTOP')
        ->set('retired', false)
        ->assertSet('status', '')
        ->assertDontSee('HOME-RETIRED');

    Livewire::actingAs($this->admin)->withQueryParams(['status' => 'sold'])->test('inventory::assets.index')
        ->assertSet('status', '')
        ->assertDontSee('HOME-RETIRED');
});

test('the holder column names who has the asset', function () {
    $held = Employee::query()->findOrFail($this->laptop->employee_id);
    Asset::factory()->forCity($this->home)->inUse()->create([
        'asset_tag' => 'HOME-IMPORTED', 'category_id' => $this->laptops->id,
        'employee_id' => null, 'holder_label' => 'Former colleague',
    ]);

    Livewire::actingAs($this->admin)->test('inventory::assets.index')
        ->assertSee($held->name)
        ->assertSee('Former colleague')
        ->assertSee('Store');
});

test('the category is named in the interface language', function () {
    app()->setLocale('ar');

    Livewire::actingAs($this->admin)->test('inventory::assets.index')->assertSee('حاسوب محمول');
});

test('the export holds only the filtered rows, without prices for a viewer', function () {
    $this->laptop->forceFill(['purchase_price' => '1200.00', 'currency' => 'USD'])->save();

    $page = Livewire::actingAs($this->admin)->test('inventory::assets.index')->set('category', (string) $this->laptops->id);
    $page->call('exportCsv')->assertFileDownloaded('assets_'.now()->format('Y-m-d').'.csv');

    $rows = registerCsvRows($page);

    expect(collect($rows)->pluck('Tag')->sort()->values()->all())->toBe(['AWAY-LAPTOP', 'HOME-LAPTOP'])
        ->and(array_keys($rows[0]))->not->toContain('Purchase price')->not->toContain('Currency')
        ->and(json_encode($rows))->not->toContain('1200');
});

test('a manager exports the price, blank for an asset outside the cities they manage', function () {
    $manager = registerViewer($this->home, ['inventory.view-city', 'inventory.view-own', 'inventory.manage']);
    $this->laptop->forceFill(['purchase_price' => '1200.00', 'currency' => 'USD'])->save();
    // Another city's asset the manager sees only because their employee holds it (accepted in I04).
    Asset::factory()->forCity($this->away)->inUse(Employee::query()->findOrFail($manager->employee_id))->create([
        'asset_tag' => 'AWAY-HELD', 'category_id' => $this->laptops->id, 'purchase_price' => '900.00', 'currency' => 'EUR',
    ]);

    $rows = collect(registerCsvRows(Livewire::actingAs($manager)->test('inventory::assets.index')))->keyBy('Tag');

    expect($rows->keys()->sort()->values()->all())->toBe(['AWAY-HELD', 'HOME-LAPTOP', 'HOME-ROUTER'])
        ->and($rows['HOME-LAPTOP']['Purchase price'])->toBe('1200.00')
        ->and($rows['HOME-LAPTOP']['Currency'])->toBe('USD')
        ->and($rows['AWAY-HELD']['Purchase price'])->toBe('')
        ->and($rows['AWAY-HELD']['Currency'])->toBe('');
});

test('the export is refused to a user who may not open the register', function () {
    $page = Livewire::actingAs($this->admin)->test('inventory::assets.index');
    $outsider = registerViewer($this->home, ['inventory.view-own']);

    $this->actingAs($outsider);

    expect(fn () => $page->instance()->exportCsv())->toThrow(AuthorizationException::class);
});

test('a full page of 25 reads the same number of queries as a short one', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        Livewire::actingAs($this->admin)->test('inventory::assets.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($this->admin)->test('inventory::assets.index')->assertOk();

        return $queries;
    };

    Asset::query()->delete();

    Asset::factory()->count(3)->inUse()->create(['center_id' => $this->homeCenter->id, 'program_id' => $this->education->id]);
    $short = $countQueries();

    Asset::factory()->count(27)->inUse()->create(['center_id' => $this->homeCenter->id, 'program_id' => $this->education->id]);
    $full = $countQueries();

    expect($full)->toBe($short);
});
