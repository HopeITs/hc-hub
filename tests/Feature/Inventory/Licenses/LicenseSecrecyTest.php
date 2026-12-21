<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Licenses\RevealLicenseKey;
use Modules\Inventory\Actions\Licenses\SaveLicense;
use Modules\Inventory\Exceptions\InvalidLicenseData;
use Modules\Inventory\Models\License;

/*
| The licence key is the one secret the module stores (I16, D3): encrypted at
| rest, absent from every page, export, array, activity row and message, and
| shown only through RevealLicenseKey (authorised, rate-limited, logged
| without the value). Every key here is invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function secrecyUser(City $city, array $permissions = ['inventory.licenses.manage']): User
{
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

/**
 * The CSV the component streams, as one string.
 */
function secrecyCsv(Testable $component): string
{
    ob_start();
    $component->instance()->exportCsv()->sendContent();

    return (string) ob_get_clean();
}

beforeEach(function () {
    $this->home = City::factory()->create();
    $this->away = City::factory()->create();
    $this->officer = secrecyUser($this->home);
    $this->stranger = secrecyUser($this->away);

    $this->license = License::factory()->forCity($this->home)->create(['product' => 'Testguard', 'license_key' => 'TEST-KEY-0001']);

    RateLimiter::clear('inventory-license-reveal:'.$this->officer->id);
});

test('the key is encrypted in the database and decrypts through the model', function () {
    $raw = DB::table('inventory_licenses')->where('id', $this->license->id)->value('license_key');

    expect($raw)->not->toBe('TEST-KEY-0001')
        ->and($raw)->not->toContain('TEST-KEY-0001')
        ->and(License::query()->find($this->license->id)->license_key)->toBe('TEST-KEY-0001');
});

test('the key is not in the register page, its snapshot, the edit modal or the export', function () {
    $this->actingAs($this->officer)->get(route('inventory.licenses.index'))
        ->assertOk()
        ->assertSee('Testguard')
        ->assertDontSee('TEST-KEY-0001');

    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->assertDontSee('TEST-KEY-0001')
        ->call('openEdit', $this->license->id)
        ->assertSet('form.license_key', '')
        ->assertDontSee('TEST-KEY-0001');

    expect(json_encode($page->instance()->all()))->not->toContain('TEST-KEY-0001');

    $csv = secrecyCsv(Livewire::actingAs($this->officer)->test('inventory::licenses.index'));

    expect($csv)->toContain('Testguard')
        ->and($csv)->not->toContain('TEST-KEY-0001')
        ->and(strtolower($csv))->not->toContain('license_key');
});

test('the key is not in toArray or toJson', function () {
    $license = License::query()->findOrFail($this->license->id);

    expect($license->toArray())->not->toHaveKey('license_key')
        ->and($license->toJson())->not->toContain('TEST-KEY-0001');
});

test('no activity row ever holds a key: not on create, on replace, on reveal or on a plain edit', function () {
    $created = app(SaveLicense::class)->handle($this->officer, [
        'product' => 'Testguard', 'license_key' => 'TEST-KEY-0002', 'city_id' => $this->home->id,
    ]);

    app(SaveLicense::class)->handle($this->officer, ['license_key' => 'TEST-KEY-0003', 'notes' => 'renewed'], $created);
    app(SaveLicense::class)->handle($this->officer, ['notes' => 'again'], $created);
    app(RevealLicenseKey::class)->handle($this->officer, $created->fresh());

    $rows = Activity::query()->where('subject_type', 'inventory_license')->where('subject_id', $created->id)->orderBy('id')->get();
    $dump = json_encode($rows->toArray());

    expect($rows->pluck('event')->all())->toContain('inventory_license.created', 'inventory_license.key_replaced', 'inventory_license.key_revealed', 'inventory_license.updated')
        ->and($dump)->not->toContain('TEST-KEY-0002')
        ->and($dump)->not->toContain('TEST-KEY-0003')
        ->and($dump)->not->toContain('license_key');
});

test('an authorised user reveals the key, and the reveal is logged with the actor and no value', function () {
    $this->actingAs($this->officer);

    $key = app(RevealLicenseKey::class)->handle($this->officer, $this->license->fresh());

    $activity = Activity::query()->where('subject_type', 'inventory_license')->where('subject_id', $this->license->id)->where('event', 'inventory_license.key_revealed')->sole();

    expect($key)->toBe('TEST-KEY-0001')
        ->and($activity->actor_id)->toBe($this->officer->id)
        ->and(json_encode($activity->toArray()))->not->toContain('TEST-KEY-0001');

    $returned = Livewire::test('inventory::licenses.index')->instance()->revealKey($this->license->id);

    expect($returned)->toBe('TEST-KEY-0001');

    $latest = Activity::query()->where('event', 'inventory_license.key_revealed')->latest('id')->first();

    expect($latest->actor_id)->toBe($this->officer->id);
});

test('a user without the permission or of another city cannot reveal the key', function () {
    $outsider = secrecyUser($this->home, []);
    $reveal = app(RevealLicenseKey::class);

    expect(fn () => $reveal->handle($outsider, $this->license->fresh()))->toThrow(AuthorizationException::class)
        ->and(fn () => $reveal->handle($this->stranger, $this->license->fresh()))->toThrow(AuthorizationException::class);

    Livewire::actingAs($outsider)->test('inventory::licenses.index')->assertForbidden();
    Livewire::actingAs($this->stranger)->test('inventory::licenses.index')->call('revealKey', $this->license->id)->assertNotFound();

    expect(Activity::query()->where('event', 'inventory_license.key_revealed')->count())->toBe(0);
});

test('the eleventh reveal inside ten minutes is refused, with no key and no activity', function () {
    $reveal = app(RevealLicenseKey::class);

    foreach (range(1, 10) as $attempt) {
        expect($reveal->handle($this->officer, $this->license->fresh()))->toBe('TEST-KEY-0001');
    }

    try {
        $reveal->handle($this->officer, $this->license->fresh());
        $refused = null;
    } catch (ValidationException $refused) {
    }

    expect($refused)->toBeInstanceOf(ValidationException::class)
        ->and(json_encode($refused->errors()))->not->toContain('TEST-KEY-0001')
        ->and(Activity::query()->where('event', 'inventory_license.key_revealed')->count())->toBe(10);

    Livewire::actingAs($this->officer)->test('inventory::licenses.index')->call('revealKey', $this->license->id)->assertOk();

    expect(Activity::query()->where('event', 'inventory_license.key_revealed')->count())->toBe(10);
});

test('a failing save shows no key in its messages', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', '')
        ->set('form.license_key', 'TEST-KEY-0042')
        ->set('form.city_id', (string) $this->home->id)
        ->call('saveLicense')
        ->assertHasErrors(['form.product']);

    expect($page->errors()->toJson())->not->toContain('TEST-KEY-0042');

    $page->set('form.product', 'Testguard')
        ->set('form.holder_kind', 'employee')
        ->set('form.employee_id', (string) $this->officer->employee_id)
        ->set('form.holder_label', 'Front desk')
        ->call('saveLicense')
        ->assertHasErrors(['form.holder_label']);

    expect($page->errors()->toJson())->not->toContain('TEST-KEY-0042');

    $refused = null;

    try {
        app(SaveLicense::class)->handle($this->officer, [
            'product' => 'Testguard', 'license_key' => 'TEST-KEY-0042', 'city_id' => $this->home->id,
            'employee_id' => $this->officer->employee_id, 'holder_label' => 'Front desk',
        ]);
    } catch (InvalidLicenseData $refused) {
    }

    expect($refused?->getMessage())->toBe(__('inventory.licenses.errors.holder_both'))
        ->and($refused->getMessage())->not->toContain('TEST-KEY-0042')
        ->and(License::query()->count())->toBe(1);
});

test('saving the edit modal with an empty key keeps the stored key, a new key replaces it and is not left in the form', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openEdit', $this->license->id)
        ->set('form.notes', 'moved to the front desk')
        ->call('saveLicense')
        ->assertHasNoErrors();

    expect(License::query()->find($this->license->id)->license_key)->toBe('TEST-KEY-0001');

    $page->call('openEdit', $this->license->id)
        ->set('form.license_key', 'TEST-KEY-0009')
        ->call('saveLicense')
        ->assertHasNoErrors()
        ->assertSet('form.license_key', '')
        ->assertDontSee('TEST-KEY-0009');

    expect(License::query()->find($this->license->id)->license_key)->toBe('TEST-KEY-0009')
        ->and(Activity::query()->where('subject_id', $this->license->id)->where('event', 'inventory_license.key_replaced')->count())->toBe(1);
});

test('I19-m9: after a failed save the typed key is not in the component state', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::licenses.index')
        ->call('openCreate')
        ->set('form.product', '')
        ->set('form.license_key', 'TEST-KEY-0077')
        ->set('form.city_id', (string) $this->home->id)
        ->call('saveLicense')
        ->assertHasErrors(['form.product'])
        ->assertSet('form.license_key', '');

    expect(json_encode($page->instance()->all()))->not->toContain('TEST-KEY-0077');
});
