<?php

use App\Support\Desk\Cards\CitiesCard;
use App\Support\Desk\Destinations;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| One Cities page (hub-nav N09, D19): HR's city fields and actions live on
| the Administration page. National HR, regional HR and the MEAL lead each
| open admin.cities.index and see and edit only their own part.
*/

const CITIES_PAGE_HR_PERMISSIONS = ['project-basics.view', 'project-basics.create', 'project-basics.update', 'project-basics.export'];

beforeEach(function () {
    HrAccess::flush();

    $this->own = City::factory()->create(['name_en' => 'Ownville', 'name_ar' => 'مدينتي', 'is_active' => true]);
    $this->other = City::factory()->create(['name_en' => 'Farville', 'name_ar' => 'البعيدة', 'is_active' => true]);

    $this->withPermissions = function (User $user, string ...$permissions): User {
        $user->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        return $user->fresh();
    };
});

test('national HR edits a city\'s slug and code on the Cities page', function () {
    $hr = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), ...CITIES_PAGE_HR_PERMISSIONS);

    $this->actingAs($hr)->get(route('admin.cities.index'))
        ->assertOk()
        ->assertSee('data-hr-settings-cities', false)
        ->assertSee('data-test="hr-settings-add-city"', false)
        ->assertSee('Farville');

    Livewire::actingAs($hr)->test('hr::settings.cities')
        ->call('openEditModal', $this->own->id)
        ->set('slug', 'own')
        ->set('code', '987')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->own->fresh())->slug->toBe('OWN')->code->toBe('987');
});

test('regional HR edits only its own governorate\'s names and hotline, and is refused another', function () {
    $hr = ($this->withPermissions)(User::factory()->role('HR-'.strtoupper(trim($this->own->slug)))->create(), ...CITIES_PAGE_HR_PERMISSIONS);
    $slug = $this->own->slug;
    $code = $this->own->code;

    $this->actingAs($hr)->get(route('admin.cities.index'))
        ->assertOk()
        ->assertSee('data-city-row="'.$this->own->id.'"', false)
        ->assertDontSee('data-city-row="'.$this->other->id.'"', false)
        ->assertDontSee('data-test="hr-settings-add-city"', false);

    Livewire::actingAs($hr)->test('hr::settings.cities')
        ->call('openEditModal', $this->own->id)
        ->set('nameEn', 'Ownville North')
        ->set('hotline', '+963 11 222 333')
        ->set('slug', 'ZZZ')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->own->fresh())
        ->name_en->toBe('Ownville North')
        ->hr_hotline->toBe('+963 11 222 333')
        ->slug->toBe($slug)
        ->code->toBe($code);

    Livewire::actingAs($hr)->test('hr::settings.cities')
        ->call('openEditModal', $this->other->id)
        ->assertNotFound();

    Livewire::actingAs($hr)->test('hr::settings.cities')
        ->call('confirmToggle', $this->other->id)
        ->assertNotFound();

    $this->actingAs($hr);

    expect(app(CitiesCard::class)->rows($hr)->pluck('key')->all())
        ->toContain('ct-'.$this->own->id)
        ->not->toContain('ct-'.$this->other->id);
});

test('a MEAL user sees the map and officers but no HR fields or actions', function () {
    $meal = ($this->withPermissions)(User::factory()->role('MEAL')->create(), 'cities.view');

    $this->actingAs($meal)->get(route('admin.cities.index'))
        ->assertOk()
        ->assertSee(__('cities.coverage_map'))
        ->assertDontSee('data-hr-settings-cities', false)
        ->assertDontSee(__('hr_settings.fields.hr_hotline'))
        ->assertDontSee('data-test="cities-manage-link"', false);

    Livewire::actingAs($meal)->test('hr::settings.cities')->assertForbidden();
});

test('someone who may open only HR\'s part sees it without the coverage map', function () {
    $hr = ($this->withPermissions)(User::factory()->create(), 'project-basics.view');

    $this->actingAs($hr)->get(route('admin.cities.index'))
        ->assertOk()
        ->assertSee('data-hr-settings-cities', false)
        ->assertDontSee(__('cities.coverage_map'))
        ->assertDontSee(__('cities.cities_covered'));

    expect(app(Destinations::class)->allows($hr, 'admin.cities.index'))->toBeTrue();
});

test('someone who may open neither part is refused the page and the sidebar item', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('admin.cities.index'))->assertForbidden();

    expect(app(Destinations::class)->allows($user, 'admin.cities.index'))->toBeFalse();
});

test('HR settings has no Cities tab and its old cities URLs lead to the Cities page', function () {
    $hr = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'project-basics.view', 'cities.view');

    $this->actingAs($hr)->get('/hr/settings/cities')->assertRedirect(route('admin.cities.index'));
    $this->actingAs($hr)->get('/hr/settings?tab=cities')->assertRedirect(route('admin.cities.index'));

    $this->actingAs($hr)->get(route('hr.settings.index'))
        ->assertOk()
        ->assertSee('data-hr-settings-tab="contract-types"', false)
        ->assertDontSee('data-hr-settings-cities', false);
});
