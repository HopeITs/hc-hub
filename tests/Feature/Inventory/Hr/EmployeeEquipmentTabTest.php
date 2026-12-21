<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| I09 slice 2: the "Asset custody" tab on an employee's profile and the
| handover / clearance form. One rule decides who reads an employee's
| custody (the employee, `inventory.view-all`, or `inventory.view-city` in
| the employee's city); a scoped viewer never reads an asset outside their
| own scope. Hr's profile page names no Inventory type: the tab comes
| through the module registry.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function eqTabUser(City $city, array $permissions, ?Employee $employee = null, string $locale = 'en'): User
{
    return Activity::withoutRecording(function () use ($city, $permissions, $employee, $locale): User {
        $employee ??= Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id, 'locale' => $locale]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * An asset the employee holds now, with its open custody.
 *
 * @param  array<string, mixed>  $attributes
 */
function eqTabHold(Employee $employee, City $city, array $attributes = [], bool $acknowledged = false): Asset
{
    return Activity::withoutRecording(function () use ($employee, $city, $attributes, $acknowledged): Asset {
        $asset = Asset::factory()->forCity($city)->inUse($employee)->create($attributes);
        $custody = Custody::factory()->open();

        if ($acknowledged) {
            $custody = $custody->acknowledged();
        }

        $custody->create(['asset_id' => $asset->id, 'employee_id' => $employee->id]);

        return $asset;
    });
}

/**
 * An asset the employee handed back (a closed custody).
 *
 * @param  array<string, mixed>  $attributes
 */
function eqTabReturned(Employee $employee, City $city, array $attributes = []): Asset
{
    return Activity::withoutRecording(function () use ($employee, $city, $attributes): Asset {
        $asset = Asset::factory()->forCity($city)->inStock()->create($attributes);

        Custody::factory()->returned()->create([
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'condition_in' => AssetCondition::Fair,
        ]);

        return $asset;
    });
}

function eqTabComponent(?User $viewer, Employee $employee): mixed
{
    return Livewire::actingAs($viewer)->test('inventory::employees.equipment', ['employeeId' => $employee->id]);
}

function eqTabProfile(?User $viewer, Employee $employee, ?string $tab = null): mixed
{
    $testable = Livewire::actingAs($viewer);

    if ($tab !== null) {
        $testable = $testable->withQueryParams(['tab' => $tab]);
    }

    return $testable->test('hr::employees.show', ['employee' => $employee]);
}

beforeEach(function () {
    $this->city = Activity::withoutRecording(fn () => City::factory()->create());
    $this->otherCity = Activity::withoutRecording(fn () => City::factory()->create());
    $this->employee = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'first_name_en' => 'Lina', 'last_name_en' => 'Mansour']));
    $this->self = eqTabUser($this->city, [], $this->employee);
    $this->all = eqTabUser($this->otherCity, ['inventory.view-all']);
    $this->scoped = eqTabUser($this->city, ['inventory.view-city']);
    $this->foreign = eqTabUser($this->otherCity, ['inventory.view-city']);
    $this->nobody = eqTabUser($this->city, []);
});

test('the tab is listed for the employee, for view-all and for view-city in the employees city', function (string $viewer) {
    eqTabProfile($this->{$viewer}, $this->employee)->assertSee(__('inventory.employee_tab.tab'));

    eqTabProfile($this->{$viewer}, $this->employee, 'asset-custody')
        ->assertSet('tab', 'asset-custody')
        ->assertSeeHtml('data-test="employee-equipment"');
})->with(['self', 'all', 'scoped']);

test('the tab is not listed for a viewer of another city or with no inventory permission, and its url falls back', function (string $viewer) {
    eqTabProfile($this->{$viewer}, $this->employee)->assertDontSee(__('inventory.employee_tab.tab'));

    eqTabProfile($this->{$viewer}, $this->employee, 'asset-custody')
        ->assertSet('tab', 'overview')
        ->assertDontSeeHtml('data-test="employee-equipment"');
})->with(['foreign', 'nobody']);

test('mounting the tab for another employee is forbidden for a viewer outside the rule', function (string $viewer) {
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-SECRET-1']);

    eqTabComponent($this->{$viewer}, $this->employee)->assertForbidden();
})->with(['foreign', 'nobody']);

test('an employee cannot mount a colleagues tab, and an unknown employee id is refused', function () {
    $stranger = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));

    eqTabComponent($this->self, $stranger)->assertForbidden();
    Livewire::actingAs($this->all)->test('inventory::employees.equipment', ['employeeId' => 999_999_999])->assertForbidden();
});

test('it shows what is in custody now and the returned history, never a price or an invoice', function () {
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-HELD-1', 'brand' => 'Dell', 'model' => 'Latitude', 'serial_number' => 'SN-HELD-1', 'purchase_price' => '1234.56', 'invoice_number' => 'INV-SECRET-9'], acknowledged: true);
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-WAITING-1']);
    eqTabReturned($this->employee, $this->city, ['asset_tag' => 'EQ-RETURNED-1', 'brand' => 'HP']);

    $html = eqTabComponent($this->scoped, $this->employee)
        ->assertSee('EQ-HELD-1')
        ->assertSee('Dell Latitude')
        ->assertSee('SN-HELD-1')
        ->assertSee('EQ-WAITING-1')
        ->assertSee(__('inventory.employee_tab.waiting'))
        ->assertSee('EQ-RETURNED-1')
        ->assertSee(AssetCondition::Fair->label())
        ->assertSeeHtml('data-test="employee-equipment-current"')
        ->assertSeeHtml('data-test="employee-equipment-returned"')
        ->assertDontSeeHtml('data-test="employee-equipment-empty"')
        ->assertDontSee('1234.56')
        ->assertDontSee('INV-SECRET-9')
        ->html();

    expect(strpos($html, 'EQ-HELD-1'))->toBeLessThan(strpos($html, 'EQ-RETURNED-1'));
});

test('with nothing held it says so and offers the next step', function () {
    eqTabComponent($this->scoped, $this->employee)
        ->assertSeeHtml('data-test="employee-equipment-empty"')
        ->assertSee(__('inventory.employee_tab.empty.heading'))
        ->assertDontSeeHtml('data-test="employee-equipment-returned"');
});

test('a city-scoped viewer does not read an asset outside their scope, the employee reads all of theirs', function () {
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-INSIDE-1']);
    eqTabHold($this->employee, $this->otherCity, ['asset_tag' => 'EQ-OUTSIDE-1']);
    eqTabReturned($this->employee, $this->otherCity, ['asset_tag' => 'EQ-OUTSIDE-RET']);

    eqTabComponent($this->scoped, $this->employee)
        ->assertSee('EQ-INSIDE-1')
        ->assertDontSee('EQ-OUTSIDE-1')
        ->assertDontSee('EQ-OUTSIDE-RET');

    eqTabComponent($this->self, $this->employee)
        ->assertSee('EQ-INSIDE-1')
        ->assertSee('EQ-OUTSIDE-1')
        ->assertSee('EQ-OUTSIDE-RET');

    eqTabComponent($this->all, $this->employee)
        ->assertSee('EQ-INSIDE-1')
        ->assertSee('EQ-OUTSIDE-1');
});

test('an asset held with no custody row (imported) is listed as held', function () {
    Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inUse($this->employee)->create(['asset_tag' => 'EQ-IMPORTED-1']));

    eqTabComponent($this->scoped, $this->employee)->assertSee('EQ-IMPORTED-1');
});

test('the tag links to the asset only for a viewer who can open it', function () {
    $asset = eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-LINK-1']);
    $link = 'href="'.route('inventory.assets.show', $asset).'"';

    eqTabComponent($this->scoped, $this->employee)->assertSeeHtml($link);
    eqTabComponent($this->self, $this->employee)->assertSee('EQ-LINK-1')->assertDontSeeHtml($link);

    $this->self->givePermissionTo(Permission::findOrCreate('inventory.view-own', 'web'));
    $viewsOwn = $this->self->fresh();
    eqTabComponent($viewsOwn, $this->employee)->assertSeeHtml($link);
});

test('the print button is there, and only the employee gets the link to My equipment', function () {
    $print = route('inventory.employees.custody-form', $this->employee->id);

    eqTabComponent($this->scoped, $this->employee)
        ->assertSeeHtml('href="'.$print.'"')
        ->assertDontSeeHtml('data-test="employee-equipment-mine"');

    $this->self->givePermissionTo(Permission::findOrCreate('inventory.view-own', 'web'));
    $viewsOwn = $this->self->fresh();

    eqTabComponent($viewsOwn, $this->employee)
        ->assertSeeHtml('data-test="employee-equipment-mine"')
        ->assertSeeHtml('href="'.route('inventory.mine').'"');
});

test('the custody form opens for the employee and a scoped viewer, and is a 404 for anyone else', function () {
    $url = route('inventory.employees.custody-form', $this->employee->id);

    $this->actingAs($this->self)->get($url)->assertOk();
    $this->actingAs($this->scoped)->get($url)->assertOk();
    $this->actingAs($this->all)->get($url)->assertOk();
    // I19-m11: out of scope answers like an unknown id, so ids are not revealed.
    $this->actingAs($this->foreign)->get($url)->assertNotFound();
    $this->actingAs($this->nobody)->get($url)->assertNotFound();
    $this->actingAs($this->scoped)->get(route('inventory.employees.custody-form', 999_999_999))->assertNotFound();
});

test('a guest is sent to sign in', function () {
    $this->get(route('inventory.employees.custody-form', $this->employee->id))->assertRedirect(route('login'));
});

test('the form lists tag, serial and condition, with both signature lines, never a price', function () {
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-FORM-1', 'brand' => 'Dell', 'model' => 'Latitude', 'serial_number' => 'SN-FORM-1', 'purchase_price' => '4321.00', 'invoice_number' => 'INV-FORM-9']);
    eqTabReturned($this->employee, $this->city, ['asset_tag' => 'EQ-FORM-RET', 'serial_number' => 'SN-FORM-RET']);

    $this->actingAs($this->scoped)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertOk()
        ->assertSeeHtml('data-test="custody-form"')
        ->assertSee(__('inventory.custody_form.title'))
        ->assertSee('Lina Mansour')
        ->assertSeeHtml('data-test="custody-form-current"')
        ->assertSee('EQ-FORM-1')
        ->assertSee('SN-FORM-1')
        ->assertSee('Dell Latitude')
        ->assertSee(AssetCondition::Good->label())
        ->assertSeeHtml('data-test="custody-form-returned"')
        ->assertSee('EQ-FORM-RET')
        ->assertSee(AssetCondition::Fair->label())
        ->assertSeeHtml('data-test="custody-form-signature-employee"')
        ->assertSeeHtml('data-test="custody-form-signature-officer"')
        ->assertDontSeeHtml('data-test="custody-form-empty"')
        ->assertDontSee('4321')
        ->assertDontSee('INV-FORM-9');
});

test('the form says so when the employee holds no equipment, and shows only what the viewer may read', function () {
    $this->actingAs($this->scoped)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertOk()
        ->assertSeeHtml('data-test="custody-form-empty"')
        ->assertSee(__('inventory.custody_form.holds_nothing'))
        ->assertSeeHtml('data-test="custody-form-signature-employee"');

    eqTabHold($this->employee, $this->otherCity, ['asset_tag' => 'EQ-FORM-OUT']);

    $this->actingAs($this->scoped)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertDontSee('EQ-FORM-OUT')
        ->assertSeeHtml('data-test="custody-form-empty"');

    $this->actingAs($this->self)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertSee('EQ-FORM-OUT')
        ->assertDontSeeHtml('data-test="custody-form-empty"');
});

test('the form prints in the readers language: Arabic and English', function () {
    eqTabHold($this->employee, $this->city, ['asset_tag' => 'EQ-LANG-1', 'serial_number' => 'SN-LANG-1']);
    $arabic = eqTabUser($this->city, ['inventory.view-city'], null, 'ar');

    $this->actingAs($arabic)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertOk()
        ->assertSee(trans('inventory.custody_form.title', [], 'ar'))
        ->assertSee(trans('inventory.custody_form.signature_employee', [], 'ar'))
        ->assertSee(trans('inventory.custody_form.signature_officer', [], 'ar'))
        ->assertSeeHtml('dir="rtl"')
        ->assertSee('EQ-LANG-1')
        ->assertDontSee(trans('inventory.custody_form.title', [], 'en'));

    $this->actingAs($this->scoped)->get(route('inventory.employees.custody-form', $this->employee->id))
        ->assertSee(trans('inventory.custody_form.title', [], 'en'))
        ->assertSeeHtml('dir="ltr"');

    $empty = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $this->actingAs($arabic)->get(route('inventory.employees.custody-form', $empty->id))
        ->assertSee(trans('inventory.custody_form.holds_nothing', [], 'ar'));
});

test('the tab costs the same number of queries with two held assets and with eight', function () {
    $few = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));
    $many = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id]));

    foreach (range(1, 2) as $number) {
        eqTabHold($few, $this->city, ['asset_tag' => 'EQ-FEW-'.$number]);
    }

    foreach (range(1, 8) as $number) {
        eqTabHold($many, $this->city, ['asset_tag' => 'EQ-MANY-'.$number]);
    }

    eqTabReturned($few, $this->city);
    eqTabReturned($many, $this->city);
    eqTabReturned($many, $this->city);
    eqTabReturned($many, $this->city);

    // Warm the permission cache so only the page's own queries are counted.
    eqTabComponent($this->scoped, $few);

    $countFor = function (Employee $employee): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        eqTabComponent($this->scoped, $employee);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    expect($countFor($many))->toBe($countFor($few));
});

test('the form and the tab never use text-base: in this theme it is a colour (white on paper), not a size', function () {
    foreach (['print/custody-form.blade.php', 'pages/employees/⚡equipment.blade.php', 'pages/employees/_equipment-item.blade.php'] as $view) {
        expect((string) file_get_contents(base_path('modules/Inventory/resources/views/'.$view)))->not->toMatch('/\btext-base\b/');
    }
});
