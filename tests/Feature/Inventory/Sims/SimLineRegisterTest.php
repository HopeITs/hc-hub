<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Sims\SaveSimLine;
use Modules\Inventory\Actions\Sims\SaveSimPlan;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Exceptions\InvalidSimData;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\SimNumber;

/*
| The SIM lines register (I15 slice 1): who may open it, that the city scope
| holds (a line with no city only for an every-city user), that every filter
| and the search only narrow the list, that the create / edit modal writes the
| normalised number through SaveSimLine and records activity, that the plans
| modal keeps the catalogue, that the CSV is the filtered list, and that a page
| of 25 reads a flat number of queries. Numbers and names are invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function simLineUser(City $city, array $permissions = ['inventory.sims.manage']): User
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
function simLineCsvRows(Testable $component): array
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

    $this->gold = SimPlan::factory()->create(['operator' => 'syriatel', 'name' => 'Gold']);
    $this->silver = SimPlan::factory()->mtn()->create(['name' => 'Silver']);
    $this->zainab = Employee::factory()->create(['first_name_en' => 'Zainab', 'last_name_en' => 'Quartzman', 'city_id' => $this->home->id]);

    $this->held = SimLine::factory()->forCity($this->home)->heldBy($this->zainab)->create(['number' => '0933000001', 'plan_id' => $this->gold->id, 'account_name' => 'Field team']);
    $this->shared = SimLine::factory()->forCity($this->home)->mtn()->status(SimStatus::Suspended)->labelled('Front desk')->create(['number' => '0944000002', 'plan_id' => $this->silver->id]);
    $this->idle = SimLine::factory()->forCity($this->home)->mtn()->status(SimStatus::Hybrid)->create(['number' => '0955000003']);
    $this->abroad = SimLine::factory()->forCity($this->away)->status(SimStatus::Cancelled)->create(['number' => '0933000004']);
    $this->nowhere = SimLine::factory()->withoutCity()->create(['number' => '0933000005']);

    $this->admin = simLineUser($this->home, ['inventory.sims.manage', 'inventory.view-all']);
    $this->officer = simLineUser($this->home);
});

test('without inventory.sims.manage the register answers 403', function (array $permissions) {
    $user = simLineUser($this->home, $permissions);

    Livewire::actingAs($user)->test('inventory::sims.index')->assertForbidden();

    $this->actingAs($user)->get(route('inventory.sims.index'))->assertForbidden();
})->with([
    'no permission' => [[]],
    'view-all only' => [['inventory.view-all']],
]);

test('an officer sees their own city only, also with another city forced in the query string', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->assertOk()
        ->assertSee('0933000001')
        ->assertSee('0944000002')
        ->assertDontSee('0933000004')
        ->assertDontSee('0933000005');

    Livewire::actingAs($this->officer)->withQueryParams(['city' => (string) $this->away->id])->test('inventory::sims.index')
        ->assertSet('city', '')
        ->assertDontSee('0933000004');

    $this->actingAs($this->officer)->get(route('inventory.sims.index'))->assertOk();
});

test('a line with no city is visible only to a user scoped to every city', function () {
    Livewire::actingAs($this->admin)->test('inventory::sims.index')
        ->assertSee('0933000005')
        ->assertSee('0933000004')
        ->assertSee('0933000001');

    expect(SimLine::query()->visibleTo($this->officer)->pluck('number')->sort()->values()->all())->toBe(['0933000001', '0944000002', '0955000003'])
        ->and(SimLine::query()->visibleTo($this->admin)->count())->toBe(5)
        ->and(SimLine::query()->visibleTo(simLineUser($this->home, []))->count())->toBe(0);
});

test('a line outside the scope cannot be opened: 404, and the Action refuses to update or move it', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')->call('openEdit', $this->abroad->id)->assertNotFound();
    Livewire::actingAs($this->officer)->test('inventory::sims.index')->call('openEdit', $this->nowhere->id)->assertNotFound();

    $save = app(SaveSimLine::class);

    expect(fn () => $save->handle($this->officer, ['notes' => 'x'], $this->abroad))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->handle($this->officer, ['city_id' => $this->away->id], $this->held))->toThrow(AuthorizationException::class)
        ->and(fn () => $save->handle($this->officer, ['city_id' => null], $this->held))->toThrow(AuthorizationException::class)
        ->and($this->held->fresh()->city_id)->toBe($this->home->id);
});

test('the filters only narrow the list', function () {
    $page = fn (array $filters) => Livewire::actingAs($this->admin)->withQueryParams($filters)->test('inventory::sims.index');

    $page(['status' => 'suspended'])->assertSee('0944000002')->assertDontSee('0933000001')->assertDontSee('0955000003');
    $page(['operator' => 'mtn'])->assertSee('0944000002')->assertSee('0955000003')->assertDontSee('0933000001');
    $page(['plan' => (string) $this->gold->id])->assertSee('0933000001')->assertDontSee('0944000002');
    $page(['holder' => 'employee'])->assertSee('0933000001')->assertDontSee('0944000002')->assertDontSee('0955000003');
    $page(['holder' => 'label'])->assertSee('0944000002')->assertDontSee('0933000001')->assertDontSee('0955000003');
    $page(['holder' => 'none'])->assertSee('0955000003')->assertSee('0933000004')->assertDontSee('0933000001')->assertDontSee('0944000002');
    $page(['city' => (string) $this->away->id])->assertSee('0933000004')->assertDontSee('0933000001');
    $page(['status' => 'nonsense', 'operator' => 'nonsense', 'holder' => 'nonsense'])->assertSet('status', '')->assertSet('operator', '')->assertSet('holder', '')->assertSee('0933000001');
});

test('the search finds a number in any spelling', function (string $term) {
    Livewire::actingAs($this->admin)->test('inventory::sims.index')
        ->set('search', $term)
        ->assertSee('0933000001')
        ->assertDontSee('0944000002')
        ->assertDontSee('0933000004');
})->with(['national' => '0933000001', 'without the zero' => '933000001', 'with the country code' => '+963 933 000 001', 'a part of it' => '3000001', 'arabic digits' => '٠٩٣٣٠٠٠٠٠١']);

test('the search also finds the holder label, the employee name and the account name', function (string $term, string $number) {
    Livewire::actingAs($this->admin)->test('inventory::sims.index')
        ->set('search', $term)
        ->assertSee($number)
        ->assertDontSee('0933000004');
})->with([
    'label' => ['Front desk', '0944000002'],
    'employee' => ['Quartzman', '0933000001'],
    'account' => ['Field team', '0933000001'],
]);

test('a number is normalised to 09XXXXXXXX with its operator, whatever way it is typed', function (string $typed, ?string $stored, ?string $operator) {
    expect(SimNumber::normalise($typed))->toBe($stored)
        ->and($stored === null ? null : SimNumber::operatorOf($stored))->toBe($operator);
})->with([
    'national' => ['0933000001', '0933000001', 'syriatel'],
    'bare nine digits' => ['933000001', '0933000001', 'syriatel'],
    'plus code' => ['+963 933 000 001', '0933000001', 'syriatel'],
    'double zero code' => ['00963933000001', '0933000001', 'syriatel'],
    'code with a zero' => ['+963 (0) 933000001', '0933000001', 'syriatel'],
    'arabic digits' => ['٠٩٤٤٠٠٠٠٠٢', '0944000002', 'mtn'],
    'dashes' => ['0955-000-003', '0955000003', 'mtn'],
    'a landline' => ['0112345678', null, null],
    'too short' => ['09330000', null, null],
    'words' => ['not a number', null, null],
    'another country' => ['+44 7911 123456', null, null],
]);

test('a term with letters and a digit does not match a number that contains the digit', function () {
    Livewire::actingAs($this->admin)->test('inventory::sims.index')
        ->set('search', 'Field 4')
        ->assertDontSee('0933000004')
        ->assertDontSee('0944000002')
        ->assertDontSee('0933000001');
});

test('a country code is read only at the start, a bare 963 form is a number, and a code alone is not', function () {
    expect(SimNumber::normalise('963933000001'))->toBe('0933000001')
        ->and(SimNumber::normalise('0963933000001'))->toBeNull()
        ->and(SimNumber::normalise('00963'))->toBeNull()
        ->and(SimNumber::normalise('963'))->toBeNull()
        ->and(SimNumber::normalise('963 11 2345678'))->toBeNull();
});

test('the search digits drop a leading 0, 963 or 00963 and keep the rest', function (string $term, string $digits) {
    expect(SimNumber::digits($term))->toBe($digits);
})->with([
    'national' => ['0933000001', '933000001'],
    'twelve digits with the code' => ['963933000001', '933000001'],
    'double zero code' => ['00963933000001', '933000001'],
    'a code alone' => ['00963', '963'],
    'no digit' => ['abc', ''],
]);

test('creating through the modal stores the normalised number, derives the operator and records activity', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->assertSet('showLineModal', true)
        ->assertSet('editingLineId', null)
        ->set('form.number', '+963 933 000 777')
        ->set('form.status', 'active')
        ->set('form.account_name', 'Survey team')
        ->set('form.plan_id', (string) $this->gold->id)
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.center_id', (string) $this->homeCenter->id)
        ->set('form.holder_kind', 'label')
        ->set('form.holder_label', 'Warehouse')
        ->set('form.credit_limit', '25.00')
        ->set('form.balance', '-3.50')
        ->call('saveLine')
        ->assertHasNoErrors()
        ->assertSet('showLineModal', false);

    $line = SimLine::query()->where('number', '0933000777')->firstOrFail();

    expect($line->operator)->toBe('syriatel')
        ->and($line->status)->toBe(SimStatus::Active)
        ->and($line->city_id)->toBe($this->home->id)
        ->and($line->center_id)->toBe($this->homeCenter->id)
        ->and($line->plan_id)->toBe($this->gold->id)
        ->and($line->employee_id)->toBeNull()
        ->and($line->holder_label)->toBe('Warehouse')
        ->and($line->credit_limit)->toBe('25.00')
        ->and($line->balance)->toBe('-3.50');

    $activity = Activity::query()->where('subject_type', 'inventory_sim_line')->where('subject_id', $line->id)->sole();

    expect($activity->event)->toBe('inventory_sim_line.created')
        ->and($activity->module)->toBe('inventory')
        ->and($activity->properties['label'])->toBe('0933000777');
});

test('a number that is not a Syrian mobile number, or that another line has, is refused on the number field', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.status', 'active')
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.number', '0112345678')
        ->call('saveLine')
        ->assertHasErrors(['form.number'])
        ->assertSet('showLineModal', true);

    $page->set('form.number', '933 000 001')->call('saveLine')->assertHasErrors(['form.number']);

    expect(SimLine::query()->count())->toBe(5);
});

test('the unique index is the last line of defence for a duplicate number', function () {
    expect(fn () => DB::table('inventory_sim_lines')->insert(['number' => '0933000001', 'operator' => 'syriatel', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);

    $duplicate = fn () => app(SaveSimLine::class)->handle($this->admin, ['number' => '+963933000001', 'status' => 'active', 'city_id' => $this->home->id]);

    expect($duplicate)->toThrow(InvalidSimData::class, __('inventory.sims.errors.duplicate_number'));
});

test('an employee and a label together are refused, and only the chosen kind is kept', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.number', '0933000778')
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.holder_kind', 'employee')
        ->set('form.employee_id', (string) $this->zainab->id)
        ->set('form.holder_label', 'Front desk')
        ->call('saveLine')
        ->assertHasErrors(['form.holder_label']);

    $page->set('form.holder_kind', 'label')->assertSet('form.employee_id', '')->assertSet('form.holder_label', '');

    expect(fn () => app(SaveSimLine::class)->handle($this->admin, [
        'number' => '0933000779', 'status' => 'active', 'city_id' => $this->home->id,
        'employee_id' => $this->zainab->id, 'holder_label' => 'Front desk',
    ]))->toThrow(InvalidSimData::class, __('inventory.sims.errors.holder_both'));

    expect(SimLine::query()->whereIn('number', ['0933000778', '0933000779'])->exists())->toBeFalse();
});

test('a forged city outside the scope is a 403, and a plan of another operator or a center of another city is refused', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.number', '0933000780')
        ->set('form.city_id', (string) $this->away->id)
        ->call('saveLine')
        ->assertForbidden();

    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.number', '0933000780')
        ->set('form.city_id', (string) $this->home->id)
        ->set('form.plan_id', (string) $this->silver->id)
        ->call('saveLine')
        ->assertHasErrors(['form.plan_id']);

    $page->set('form.plan_id', '')->set('form.center_id', (string) $this->awayCenter->id)->call('saveLine')->assertHasErrors(['form.center_id']);

    expect(SimLine::query()->where('number', '0933000780')->exists())->toBeFalse();
});

test('a user scoped to some cities cannot save a line with no city, an every-city user can', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.number', '0933000781')
        ->set('form.city_id', '')
        ->call('saveLine')
        ->assertHasErrors(['form.city_id']);

    expect(fn () => app(SaveSimLine::class)->handle($this->officer, ['number' => '0933000781', 'status' => 'active']))->toThrow(AuthorizationException::class);

    Livewire::actingAs($this->admin)->test('inventory::sims.index')
        ->call('openCreate')
        ->set('form.number', '0933000781')
        ->set('form.city_id', '')
        ->call('saveLine')
        ->assertHasNoErrors();

    expect(SimLine::query()->where('number', '0933000781')->value('city_id'))->toBeNull();
});

test('a retired plan cannot be given to a line, but the line that already has it keeps it', function () {
    $this->gold->update(['is_active' => false]);

    expect(fn () => app(SaveSimLine::class)->handle($this->admin, ['number' => '0933000782', 'status' => 'active', 'city_id' => $this->home->id, 'plan_id' => $this->gold->id]))
        ->toThrow(InvalidSimData::class, __('inventory.sims.errors.plan_inactive'));

    $kept = app(SaveSimLine::class)->handle($this->admin, ['notes' => 'still on Gold', 'plan_id' => $this->gold->id], $this->held);

    expect($kept->plan_id)->toBe($this->gold->id);
});

test('editing a status change records status_changed with the names in both languages', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openEdit', $this->held->id)
        ->assertSet('showLineModal', true)
        ->assertSet('editingLineId', $this->held->id)
        ->assertSet('form.number', '0933000001')
        ->assertSet('form.holder_kind', 'employee')
        ->set('form.status', 'suspended')
        ->call('saveLine')
        ->assertHasNoErrors()
        ->assertSet('showLineModal', false)
        ->assertSet('editingLineId', null);

    $activity = Activity::query()->where('subject_type', 'inventory_sim_line')->where('subject_id', $this->held->id)->latest('id')->firstOrFail();

    expect($this->held->fresh()->status)->toBe(SimStatus::Suspended)
        ->and($activity->event)->toBe('inventory_sim_line.status_changed')
        ->and($activity->changes['status'])->toBe(['active', 'suspended'])
        ->and($activity->properties['names']['status'])->toEqual([
            ['en' => 'Active', 'ar' => __('enums.inventory.sim_status.active', [], 'ar')],
            ['en' => 'Suspended', 'ar' => __('enums.inventory.sim_status.suspended', [], 'ar')],
        ]);
});

test('editing the holder records holder_changed from and to, with the employee names kept', function () {
    $nour = Employee::factory()->create(['first_name_en' => 'Nour', 'last_name_en' => 'Basaltson', 'city_id' => $this->home->id]);

    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openEdit', $this->held->id)
        ->set('form.employee_id', (string) $nour->id)
        ->call('saveLine')
        ->assertHasNoErrors();

    $activity = Activity::query()->where('subject_type', 'inventory_sim_line')->where('subject_id', $this->held->id)->latest('id')->firstOrFail();

    expect($this->held->fresh()->employee_id)->toBe($nour->id)
        ->and($activity->event)->toBe('inventory_sim_line.holder_changed')
        ->and($activity->changes['employee_id'])->toEqual([$this->zainab->id, $nour->id])
        ->and($activity->properties['names']['employee_id'][0]['en'])->toContain('Zainab')
        ->and($activity->properties['names']['employee_id'][1]['en'])->toContain('Nour');

    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openEdit', $this->held->id)
        ->set('form.holder_kind', 'label')
        ->set('form.holder_label', 'Night shift')
        ->call('saveLine')
        ->assertHasNoErrors();

    $labelled = Activity::query()->where('subject_type', 'inventory_sim_line')->where('subject_id', $this->held->id)->latest('id')->firstOrFail();

    expect($labelled->event)->toBe('inventory_sim_line.holder_changed')
        ->and($this->held->fresh()->holder_label)->toBe('Night shift')
        ->and($this->held->fresh()->employee_id)->toBeNull();
});

test('closing the modal resets the form and the locked id', function () {
    Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openEdit', $this->held->id)
        ->call('closeLine')
        ->assertSet('showLineModal', false)
        ->assertSet('editingLineId', null)
        ->assertSet('form.number', '');
});

test('the plans modal adds a plan, keeps (operator, name) unique, and retires a plan instead of deleting it', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index')
        ->call('openPlans')
        ->assertSet('showPlansModal', true)
        ->set('planForm.operator', 'mtn')
        ->set('planForm.name', 'Starter')
        ->set('planForm.price', '5.5')
        ->set('planForm.data', '1.5 GB')
        ->set('planForm.sms', '300 sms')
        ->set('planForm.minutes', 'Unlimited')
        ->call('savePlan')
        ->assertHasNoErrors();

    $plan = SimPlan::query()->where('name', 'Starter')->firstOrFail();

    expect($plan->operator)->toBe('mtn')
        ->and($plan->price)->toBe('5.50')
        ->and($plan->data)->toBe('1.5 GB')
        ->and($plan->minutes)->toBe('Unlimited')
        ->and($plan->is_active)->toBeTrue();

    $page->set('planForm.operator', 'mtn')->set('planForm.name', 'Starter')->call('savePlan')->assertHasErrors(['planForm.name']);
    $page->set('planForm.operator', 'syriatel')->call('savePlan')->assertHasNoErrors();

    $page->call('togglePlan', $plan->id);

    expect($plan->fresh()->is_active)->toBeFalse()
        ->and(SimPlan::query()->count())->toBe(4)
        ->and(Activity::query()->where('subject_type', 'inventory_sim_plan')->where('subject_id', $plan->id)->orderBy('id')->pluck('event')->all())->toBe(['inventory_sim_plan.created', 'inventory_sim_plan.updated']);

    $page->call('editPlan', $this->gold->id)->assertSet('planForm.name', 'Gold')->set('planForm.name', 'Gold Plus')->call('savePlan')->assertHasNoErrors();

    expect($this->gold->fresh()->name)->toBe('Gold Plus');
});

test('a plan that lines are on cannot change operator', function () {
    expect(fn () => app(SaveSimPlan::class)->handle($this->admin, ['operator' => 'mtn'], $this->gold))
        ->toThrow(InvalidSimData::class, __('inventory.sims.errors.plan_in_use'));
});

test('the plans modal, the line modal and the plan Action answer 403 to a user without the right', function () {
    $outsider = simLineUser($this->home, []);
    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index');

    $this->actingAs($outsider);

    expect(fn () => $page->instance()->openPlans())->toThrow(AuthorizationException::class)
        ->and(fn () => $page->instance()->savePlan())->toThrow(AuthorizationException::class)
        ->and(fn () => $page->instance()->togglePlan($this->gold->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $page->instance()->openCreate())->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveSimPlan::class)->handle($outsider, ['operator' => 'mtn', 'name' => 'Nope']))->toThrow(AuthorizationException::class);

    expect(SimPlan::query()->where('name', 'Nope')->exists())->toBeFalse();
});

test('the policy follows inventory.sims.manage in the line\'s city', function () {
    expect($this->officer->can('viewAny', SimLine::class))->toBeTrue()
        ->and($this->officer->can('view', $this->held))->toBeTrue()
        ->and($this->officer->can('update', $this->held))->toBeTrue()
        ->and($this->officer->can('view', $this->abroad))->toBeFalse()
        ->and($this->officer->can('update', $this->nowhere))->toBeFalse()
        ->and($this->officer->can('create', [SimLine::class, $this->home->id]))->toBeTrue()
        ->and($this->officer->can('create', [SimLine::class, $this->away->id]))->toBeFalse()
        ->and($this->officer->can('create', SimLine::class))->toBeTrue()
        ->and($this->officer->can('managePlans', SimLine::class))->toBeTrue()
        ->and($this->admin->can('update', $this->nowhere))->toBeTrue()
        ->and(simLineUser($this->home, [])->can('viewAny', SimLine::class))->toBeFalse();
});

test('the export is the filtered list in the viewer\'s scope', function () {
    $rows = collect(simLineCsvRows(Livewire::actingAs($this->officer)->test('inventory::sims.index')))->keyBy('Number');

    expect($rows->keys()->sort()->values()->all())->toBe(['0933000001', '0944000002', '0955000003'])
        ->and($rows['0933000001']['Operator'])->toBe(__('inventory.sims.operators.syriatel'))
        ->and($rows['0933000001']['Plan'])->toBe('Gold')
        ->and($rows['0933000001']['Account name'])->toBe('Field team')
        ->and($rows['0933000001']['Holder'])->toContain('Zainab')
        ->and($rows['0944000002']['Holder'])->toBe('Front desk')
        ->and($rows['0944000002']['Status'])->toBe(SimStatus::Suspended->label())
        ->and($rows['0944000002']['City'])->toBe($this->home->name)
        ->and(array_keys($rows['0933000001']))->toContain('Credit limit', 'Balance', 'Notes', 'Center');

    $filtered = collect(simLineCsvRows(Livewire::actingAs($this->admin)->withQueryParams(['operator' => 'mtn'])->test('inventory::sims.index')))->pluck('Number')->sort()->values()->all();

    expect($filtered)->toBe(['0944000002', '0955000003']);
});

test('the export is refused to a user who may not open the register', function () {
    $page = Livewire::actingAs($this->officer)->test('inventory::sims.index');

    $this->actingAs(simLineUser($this->home, []));

    expect(fn () => $page->instance()->exportCsv())->toThrow(AuthorizationException::class);
});

test('a full page of 25 reads the same number of queries as a short one', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        Livewire::actingAs($this->admin)->test('inventory::sims.index');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::actingAs($this->admin)->test('inventory::sims.index')->assertOk();

        return $queries;
    };

    SimLine::query()->delete();

    SimLine::factory()->count(3)->forCity($this->home)->heldBy()->create(['plan_id' => $this->gold->id, 'center_id' => $this->homeCenter->id]);
    $short = $countQueries();

    SimLine::factory()->count(27)->forCity($this->home)->heldBy()->create(['plan_id' => $this->gold->id, 'center_id' => $this->homeCenter->id]);
    $full = $countQueries();

    expect($full)->toBe($short);
});
