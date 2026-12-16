<?php

use App\Support\Desk\Destinations;
use App\Support\XlsxExport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Permission;

/*
| One Centers page (hub-nav N10, D20): HR's facts on the centers (working
| hours, positions, current headcount) and its export live on centers.index,
| for centers.view holders only, regional HR its own governorates only.
| /hr/centers goes; the page opens to whoever could open either page.
*/

beforeEach(function () {
    HrAccess::flush();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->travelTo('2026-10-21 10:00:00');

    $this->own = City::factory()->create(['name_en' => 'Ownville', 'name_ar' => 'مدينتي', 'is_active' => true]);
    $this->other = City::factory()->create(['name_en' => 'Farville', 'name_ar' => 'البعيدة', 'is_active' => true]);
    $this->program = Program::factory()->unassigned()->create()->id;

    $this->ownCenter = Center::factory()->create(['city_id' => $this->own->id, 'name_en' => 'Own Hope Center', 'name_ar' => 'مركز الأمل', 'open_at' => '08:00:00', 'close_at' => '15:30:00']);
    $this->otherCenter = Center::factory()->create(['city_id' => $this->other->id, 'name_en' => 'Far Hope Center', 'name_ar' => 'مركز بعيد', 'open_at' => '09:00:00', 'close_at' => '17:00:00']);

    /** Someone working now on a position at $center. */
    $this->worker = function (Center $center): void {
        Contract::factory()
            ->for(Employee::factory()->create(['city_id' => $center->city_id]))
            ->for(Position::factory()->create(['program_id' => $this->program, 'city_id' => $center->city_id, 'center_id' => $center->id, 'max_emp' => 1]))
            ->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
    };

    $this->withPermissions = function (User $user, string ...$permissions): User {
        $user->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

        return $user->fresh();
    };
});

test('regional HR sees hours, positions and headcount on its own centers and not on another governorate\'s', function () {
    ($this->worker)($this->ownCenter);
    ($this->worker)($this->ownCenter);
    ($this->worker)($this->otherCenter);
    $hr = ($this->withPermissions)(User::factory()->role('HR-'.strtoupper(trim($this->own->slug)))->create(), 'centers.view');

    $this->actingAs($hr)->get(route('centers.index'))
        ->assertOk()
        ->assertSee('data-centers-hr-part', false)
        ->assertSee('data-center-row="'.$this->ownCenter->id.'"', false)
        ->assertSee('08:00 – 15:30')
        ->assertSee('data-center-positions="'.$this->ownCenter->id.'">2<', false)
        ->assertSee('data-center-headcount="'.$this->ownCenter->id.'">2<', false)
        ->assertDontSee('data-center-row="'.$this->otherCenter->id.'"', false)
        ->assertDontSee('09:00 – 17:00');
});

test('a MEAL user sees the center cards without HR\'s facts', function () {
    $meal = userWithRole('MEAL');

    expect($meal->can('centers.view'))->toBeFalse();

    $this->actingAs($meal)->get(route('centers.index'))
        ->assertOk()
        ->assertSee('data-test="centers-mine-toggle"', false)
        ->assertDontSee('data-centers-hr-part', false)
        ->assertDontSee('08:00 – 15:30');

    Livewire::actingAs($meal)->test('hr::settings.centers')->assertForbidden();
});

test('a user with only centers.view opens the page and is offered it, without the proposal centers', function () {
    $hrOnly = ($this->withPermissions)(User::factory()->create(), 'centers.view');

    $this->actingAs($hrOnly)->get(route('centers.index'))
        ->assertOk()
        ->assertSee('data-centers-hr-part', false)
        ->assertSee('data-center-row="'.$this->otherCenter->id.'"', false)
        ->assertDontSee('data-test="centers-mine-toggle"', false)
        ->assertDontSee('data-test="create-center-button"', false);

    expect(app(Destinations::class)->allows($hrOnly, 'centers.index'))->toBeTrue();
});

test('someone with neither right is refused the page and not offered it', function () {
    $roleless = User::factory()->create();

    $this->actingAs($roleless)->get(route('centers.index'))->assertForbidden();

    expect(app(Destinations::class)->allows($roleless, 'centers.index'))->toBeFalse();
});

test('HR\'s centers page redirects to the Centers page and HR settings points there', function () {
    $hr = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'centers.view', 'project-basics.view');

    $this->actingAs($hr)->get('/hr/centers')->assertStatus(301)->assertRedirect(route('centers.index'));

    $this->actingAs($hr)->get(route('hr.settings.index'))
        ->assertOk()
        ->assertSee('href="'.route('centers.index').'"', false);
});

test('the export moves to the Centers page with the same columns, for whoever may export', function () {
    $exporter = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'centers.view', 'centers.export');
    $viewer = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'centers.view');

    $this->actingAs($exporter)->get(route('centers.index'))->assertSee('data-test="export-centers"', false);
    $this->actingAs($viewer)->get(route('centers.index'))->assertDontSee('data-test="export-centers"', false);

    $export = Livewire::actingAs($exporter)->test('hr::settings.centers')->call('exportXlsx')
        ->assertFileDownloaded('centers_'.now()->format('Y-m-d').'.xlsx', contentType: XlsxExport::CONTENT_TYPE);
    $path = tempnam(sys_get_temp_dir(), 'centers');
    file_put_contents($path, base64_decode((string) data_get($export->effects, 'download.content')));
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
    }
    $reader->close();
    unlink($path);
    $header = $rows[0] ?? [];

    expect($header)->toBe([
        __('hr_employees.fields.id'), __('hr_settings.fields.name_ar'), __('hr_settings.fields.name_en'), __('common.city'),
        __('hr_settings.centers.hours'), __('hr_settings.centers.address'), __('hr_settings.cities.positions'),
        __('hr_settings.cities.employees'), __('common.status'),
    ]);
});

test('HR\'s facts cost the same number of queries however many centers there are', function () {
    $hr = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'centers.view');
    ($this->worker)($this->ownCenter);

    $queriesFor = function () use ($hr): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($hr)->test('hr::settings.centers');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $queriesFor(); // Warm the remembered lookups (city names, options) once.
    $few = $queriesFor();

    foreach (range(1, 5) as $index) {
        ($this->worker)(Center::factory()->create(['city_id' => $this->own->id, 'name_en' => 'Extra '.$index]));
    }

    expect($queriesFor())->toBe($few);
});
