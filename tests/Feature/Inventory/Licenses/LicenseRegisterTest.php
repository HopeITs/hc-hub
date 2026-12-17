<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Licenses\SaveLicense;
use Modules\Inventory\Exceptions\InvalidLicenseData;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\License;

/*
| The software licences register (I16 slice 1): who may open it, that the city
| scope holds (a licence with no city only for an every-city user), that every
| filter and the search only narrow the list, that the modal writes through
| SaveLicense and records activity, that expiringWithin is inclusive at both
| ends, that the CSV is the filtered list, and that a page of 25 reads a flat
| number of queries. Products, keys and names are invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function licenseUser(City $city, array $permissions = ['inventory.licenses.manage']): User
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
function licenseCsvRows(Testable $component): array
{
    ob_start();
    $component->instance()->exportCsv()->sendContent();
    $csv = ltrim((string) ob_get_clean(), "\xEF\xBB\xBF");

    $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv), fn (string $line): bool => trim($line) !== '')));
    $headings = array_shift($lines);

    return array_map(fn (array $line): array => array_combine($headings, $line), $lines);
}

/**
 * The products the component shows, sorted.
 *
 * @return list<string>
 */
function licenseShown(Testable $component): array
{
    $products = $component->instance()->licenses->pluck('product')->all();
    sort($products);

    return $products;
}

beforeEach(function () {
    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->programme = Program::factory()->create();
    $this->zainab = Employee::factory()->create(['first_name_en' => 'Zainab', 'last_name_en' => 'Quartzman', 'city_id' => $this->home->id]);

    $this->expired = License::factory()->forCity($this->home)->expired(3)->heldBy($this->zainab)->create(['product' => 'Alphaguard', 'type' => 'Business']);
    $this->soon = License::factory()->forCity($this->home)->expiringIn(10)->labelled('Front desk')->create(['product' => 'Betashield', 'type' => 'Home', 'program_id' => $this->programme->id, 'notes' => 'renew in January']);
    $this->later = License::factory()->forCity($this->home)->expiringIn(90)->create(['product' => 'Gammasafe', 'type' => 'Business', 'is_needed' => false]);
    $this->undated = License::factory()->forCity($this->home)->create(['product' => 'Deltalock']);
    $this->abroad = License::factory()->forCity($this->away)->create(['product' => 'Epsilonwall']);
    $this->nowhere = License::factory()->withoutCity()->create(['product' => 'Zetaproof']);

    $this->admin = licenseUser($this->home, ['inventory.licenses.manage', 'inventory.view-all']);
    $this->officer = licenseUser($this->home);
});

test('without inventory.licenses.manage the register answers 403', function (array $permissions) {
    $user = licenseUser($this->home, $permissions);

    Livewire::actingAs($user)->test('inventory::licenses.index')->assertForbidden();

    $this->actingAs($user)->get(route('inventory.licenses.index'))->assertForbidden();
})->with([
    'no permission' => [[]],
    'view-all only' => [['inventory.view-all']],
]);

test('an officer sees their own city only, also with another city forced in the query string', function () {
    Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->assertOk()
        ->assertSee('Alphaguard')
        ->assertSee('Deltalock')
        ->assertDontSee('Epsilonwall')
        ->assertDontSee('Zetaproof');

    Livewire::actingAs($this->officer)->withQueryParams(['city' => (string) $this->away->id])->test('inventory::licenses.index')
        ->assertSet('city', '')
        ->assertDontSee('Epsilonwall');

    $this->actingAs($this->officer)->get(route('inventory.licenses.index'))->assertOk();
});

test('a licence with no city is visible only to a user scoped to every city', function () {
    Livewire::actingAs($this->admin)->test('inventory::licenses.index')
        ->assertSee('Zetaproof')
        ->assertSee('Epsilonwall')
        ->assertSee('Alphaguard');

    expect(License::query()->visibleTo($this->officer)->count())->toBe(4)
        ->and(License::query()->visibleTo($this->admin)->count())->toBe(6)
        ->and(License::query()->visibleTo(licenseUser($this->home, []))->count())->toBe(0);
});

test('a licence outside the scope cannot be opened: 404, and the Action refuses to update or move it', function () {
    Livewire::actingAs($this->officer)->test('inventory::licenses.index')->call('openEdit', $this->abroad->id)->assertNotFound();
    Livewire::actingAs($this->officer)->test('inventory::licenses.index')->call('openEdit', $this->nowhere->id)->assertNotFound();

    $save = app(SaveLicense::class);

    expect(fn () => $save->handle($this->officer, ['notes' => 'x'], $this->abroad))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->handle($this->officer, ['city_id' => $this->away->id], $this->expired))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->handle($this->officer, ['city_id' => null], $this->expired))->toThrow(AuthorizationException::class)
        ->and($this->expired->fresh()->city_id)->toBe($this->home->id);
});

test('the filters only narrow the list', function () {
    $shown = fn (array $filters): array => licenseShown(Livewire::actingAs($this->admin)->withQueryParams($filters)->test('inventory::licenses.index'));

    expect($shown(['product' => 'Betashield']))->toBe(['Betashield'])
        ->and($shown(['type' => 'Business']))->toBe(['Alphaguard', 'Gammasafe'])
        ->and($shown(['expiry' => 'expired']))->toBe(['Alphaguard'])
        ->and($shown(['expiry' => 'soon']))->toBe(['Betashield'])
        ->and($shown(['expiry' => 'later']))->toBe(['Gammasafe'])
        ->and($shown(['expiry' => 'none']))->toBe(['Deltalock', 'Epsilonwall', 'Zetaproof'])
        ->and($shown(['program' => (string) $this->programme->id]))->toBe(['Betashield'])
        ->and($shown(['city' => (string) $this->away->id]))->toBe(['Epsilonwall'])
        ->and($shown(['needed' => 'no']))->toBe(['Gammasafe'])
        ->and($shown(['needed' => 'yes']))->not->toContain('Gammasafe')->toContain('Alphaguard')
        ->and($shown(['product' => 'Nonsense', 'expiry' => 'nonsense', 'needed' => 'nonsense', 'type' => 'Nonsense']))->toHaveCount(6);
});

test('the search finds the product, type, user label, notes and employee name, never the key', function (string $term, string $product) {
    $page = Livewire::actingAs($this->admin)->test('inventory::licenses.index')->set('search', $term);

    expect(licenseShown($page))->toBe([$product]);
})->with([
    'product' => ['Betashield', 'Betashield'],
    'type' => ['Home', 'Betashield'],
    'label' => ['Front desk', 'Betashield'],
    'notes' => ['January', 'Betashield'],
    'employee' => ['Quartzman', 'Alphaguard'],
]);

test('searching for a key finds nothing', function () {
    License::factory()->forCity($this->home)->create(['product' => 'Keyholder', 'license_key' => 'TEST-KEY-7777']);

    $page = Livewire::actingAs($this->admin)->test('inventory::licenses.index')->set('search', 'TEST-KEY-7777');

    expect(licenseShown($page))->toBe([]);
});

test('expiringWithin includes today and the last day and leaves out yesterday and the day after', function () {
    $edge = fn (int $offset): License => License::factory()->forCity($this->home)->expiringIn($offset)->create(['product' => 'Edge '.$offset]);

    foreach ([-1, 0, 30, 31] as $offset) {
        $edge($offset);
    }

    $found = License::query()->expiringWithin(30)->where('product', 'like', 'Edge %')->orderBy('product')->pluck('product')->all();

    expect($found)->toBe(['Edge 0', 'Edge 30'])
        ->and(License::query()->expiringWithin(30)->pluck('product')->all())->toContain('Betashield')->not->toContain('Alphaguard', 'Gammasafe', 'Deltalock');
});

test('creating through the modal stores an encrypted key, records activity and closes the modal', function () {
    $asset = Asset::factory()->create(['city_id' => $this->home->id]);

    Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->assertSet('showLicenseModal', true)
        ->assertSet('editingLicenseId', null)
        ->set('form.product', 'Kaspertest')
        ->set('form.type', 'Business')
        ->set('form.license_key', 'TEST-KEY-5555')
        ->set('form.expires_at', now()->addDays(40)->toDateString())
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.program_id', (string) $this->programme->id)
        ->set('form.asset_id', (string) $asset->id)
        ->set('form.holder_kind', 'label')
        ->set('form.holder_label', 'Warehouse')
        ->call('saveLicense')
        ->assertHasNoErrors()
        ->assertSet('showLicenseModal', false)
        ->assertSet('form.license_key', '');

    $license = License::query()->where('product', 'Kaspertest')->firstOrFail();

    expect($license->license_key)->toBe('TEST-KEY-5555')
        ->and(DB::table('inventory_licenses')->where('id', $license->id)->value('license_key'))->not->toContain('TEST-KEY-5555')
        ->and($license->is_needed)->toBeTrue()
        ->and($license->city_id)->toBe($this->home->id)
        ->and($license->program_id)->toBe($this->programme->id)
        ->and($license->asset_id)->toBe($asset->id)
        ->and($license->employee_id)->toBeNull()
        ->and($license->holder_label)->toBe('Warehouse');

    $activity = Activity::query()->where('subject_type', 'inventory_license')->where('subject_id', $license->id)->sole();

    expect($activity->event)->toBe('inventory_license.created')
        ->and($activity->properties['label'])->toBe('Kaspertest');
});

test('the key is required on create, the product always, and an employee and a label together are refused', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', 'Kaspertest')
        ->set('form.city_id', (string) $this->home->id)
        ->call('saveLicense')
        ->assertHasErrors(['form.license_key'])
        ->assertSet('showLicenseModal', true);

    $page->set('form.license_key', 'TEST-KEY-5556')
        ->set('form.product', '')
        ->call('saveLicense')
        ->assertHasErrors(['form.product']);

    $page->set('form.product', 'Kaspertest')
        ->set('form.holder_kind', 'employee')
        ->set('form.employee_id', (string) $this->zainab->id)
        ->set('form.holder_label', 'Front desk')
        ->call('saveLicense')
        ->assertHasErrors(['form.holder_label']);

    $page->set('form.holder_kind', 'label')->assertSet('form.employee_id', '')->assertSet('form.holder_label', '');

    expect(fn () => app(SaveLicense::class)->handle($this->admin, ['product' => 'X', 'license_key' => 'TEST-KEY-5557', 'city_id' => $this->home->id, 'employee_id' => $this->zainab->id, 'holder_label' => 'Front desk']))
        ->toThrow(InvalidLicenseData::class, __('inventory.licenses.errors.holder_both'))
        ->and(fn () => app(SaveLicense::class)->handle($this->admin, ['product' => 'X', 'city_id' => $this->home->id]))
        ->toThrow(InvalidLicenseData::class, __('inventory.licenses.errors.key_missing'))
        ->and(License::query()->count())->toBe(6);
});

test('a forged city is a 403, a user scoped to some cities must give a city, an every-city user need not', function () {
    Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', 'Kaspertest')
        ->set('form.license_key', 'TEST-KEY-5558')
        ->set('form.city_id', (string) $this->away->id)
        ->call('saveLicense')
        ->assertForbidden();

    Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', 'Kaspertest')
        ->set('form.license_key', 'TEST-KEY-5558')
        ->set('form.city_id', '')
        ->call('saveLicense')
        ->assertHasErrors(['form.city_id']);

    Livewire::actingAs($this->admin)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', 'Kaspertest')
        ->set('form.license_key', 'TEST-KEY-5558')
        ->set('form.city_id', '')
        ->call('saveLicense')
        ->assertHasNoErrors();

    expect(License::query()->where('product', 'Kaspertest')->value('city_id'))->toBeNull();
});

test('a device of another city cannot be linked', function () {
    $foreign = Asset::factory()->create(['city_id' => $this->away->id]);

    expect(fn () => app(SaveLicense::class)->handle($this->admin, ['asset_id' => $foreign->id], $this->expired))
        ->toThrow(InvalidLicenseData::class, __('inventory.licenses.errors.asset_outside_city'));
});

test('the device list offers only devices of a city in the viewer\'s scope, also with a forged city', function () {
    $own = Asset::factory()->create(['city_id' => $this->home->id]);
    $foreign = Asset::factory()->create(['city_id' => $this->away->id]);

    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')->call('openCreate');

    expect($page->set('form.city_id', (string) $this->away->id)->instance()->assetOptions)->toBe([])
        ->and($page->set('form.city_id', (string) $this->home->id)->instance()->assetOptions)->toHaveKey($own->id)->not->toHaveKey($foreign->id);
});

test('editing the user records holder_changed and the device link is independent of the holder', function () {
    $nour = Employee::factory()->create(['first_name_en' => 'Nour', 'last_name_en' => 'Basaltson', 'city_id' => $this->home->id]);
    $asset = Asset::factory()->create(['city_id' => $this->home->id]);

    Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openEdit', $this->expired->id)
        ->assertSet('showLicenseModal', true)
        ->assertSet('form.holder_kind', 'employee')
        ->assertSet('form.license_key', '')
        ->set('form.employee_id', (string) $nour->id)
        ->set('form.asset_id', (string) $asset->id)
        ->call('saveLicense')
        ->assertHasNoErrors();

    $activity = Activity::query()->where('subject_type', 'inventory_license')->where('subject_id', $this->expired->id)->latest('id')->firstOrFail();

    expect($this->expired->fresh()->employee_id)->toBe($nour->id)
        ->and($this->expired->fresh()->asset_id)->toBe($asset->id)
        ->and($activity->event)->toBe('inventory_license.holder_changed')
        ->and($activity->properties['names']['employee_id'][0]['en'])->toContain('Zainab')
        ->and($activity->properties['names']['employee_id'][1]['en'])->toContain('Nour');
});

test('the policy follows inventory.licenses.manage in the licence\'s city', function () {
    expect($this->officer->can('viewAny', License::class))->toBeTrue()
        ->and($this->officer->can('view', $this->expired))->toBeTrue()
        ->and($this->officer->can('update', $this->expired))->toBeTrue()
        ->and($this->officer->can('viewKey', $this->expired))->toBeTrue()
        ->and($this->officer->can('viewKey', $this->abroad))->toBeFalse()
        ->and($this->officer->can('viewKey', $this->nowhere))->toBeFalse()
        ->and($this->officer->can('create', [License::class, $this->away->id]))->toBeFalse()
        ->and($this->admin->can('viewKey', $this->nowhere))->toBeTrue()
        ->and(licenseUser($this->home, [])->can('viewAny', License::class))->toBeFalse();
});

test('the export is the filtered list in the viewer\'s scope', function () {
    $rows = collect(licenseCsvRows(Livewire::actingAs($this->officer)->test('inventory::licenses.index')))->keyBy('Product');

    expect($rows->keys()->sort()->values()->all())->toBe(['Alphaguard', 'Betashield', 'Deltalock', 'Gammasafe'])
        ->and($rows['Alphaguard']['Used by'])->toContain('Zainab')
        ->and($rows['Betashield']['Used by'])->toBe('Front desk')
        ->and($rows['Betashield']['Expires'])->toBe(now()->addDays(10)->toDateString())
        ->and($rows['Betashield']['Notes'])->toBe('renew in January')
        ->and($rows['Gammasafe']['Still needed'])->toBe(__('common.no'));

    $filtered = collect(licenseCsvRows(Livewire::actingAs($this->admin)->withQueryParams(['expiry' => 'none'])->test('inventory::licenses.index')))->pluck('Product')->sort()->values()->all();

    expect($filtered)->toBe(['Deltalock', 'Epsilonwall', 'Zetaproof']);
});

test('the export is refused to a user who may not open the register', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index');

    $this->actingAs(licenseUser($this->home, []));

    expect(fn () => $page->instance()->exportCsv())->toThrow(AuthorizationException::class)
        ->and(fn () => $page->instance()->revealKey($this->expired->id))->toThrow(AuthorizationException::class);
});

test('a full page of 25 reads the same number of queries as a short one', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        Livewire::actingAs($this->admin)->test('inventory::licenses.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($this->admin)->test('inventory::licenses.index')->assertOk();

        return $queries;
    };

    License::query()->delete();

    License::factory()->count(3)->forCity($this->home)->heldBy()->expiringIn(5)->create(['program_id' => $this->programme->id]);
    $short = $countQueries();

    License::factory()->count(27)->forCity($this->home)->heldBy()->expiringIn(5)->create(['program_id' => $this->programme->id]);
    $full = $countQueries();

    expect($full)->toBe($short);
});
