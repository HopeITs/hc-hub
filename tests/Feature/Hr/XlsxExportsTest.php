<?php

use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\AttendanceDayDecision;
use Modules\Hr\Models\AttendanceImport;
use Modules\Hr\Models\AttendancePunch;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\ReferenceTables;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Permission;

/*
| Every Excel (.xlsx) export of the HR pages: the list or report downloads as a real workbook whose
| first row is the heading row, and the same page without the export permission is refused.
*/

/**
 * The sheets of an .xlsx file's bytes: sheet name => rows (lists of cell values).
 *
 * @return array<string, list<list<mixed>>>
 */
function xlsxSheets(string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $bytes);

    $reader = new Reader;
    $reader->open($path);
    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }

    $reader->close();
    unlink($path);

    return $sheets;
}

/**
 * The first sheet's rows of the file a Livewire action just offered for download.
 *
 * @return list<list<mixed>>
 */
function downloadedRows(Testable $component, string $filename): array
{
    $component->assertFileDownloaded($filename, contentType: XlsxExport::CONTENT_TYPE);

    return array_values(xlsxSheets(base64_decode((string) data_get($component->effects, 'download.content'))))[0] ?? [];
}

/**
 * An HR account holding the given permissions on top of the page's own view permission.
 */
function xlsxUser(string ...$permissions): User
{
    $user = User::factory()->role('HR-SYR')->create();

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

beforeEach(function () {
    $this->city = City::factory()->create();
});

test('the workbook writer makes sheets with safe names and keeps text from running as formulas', function () {
    $response = XlsxExport::sheets('book.xlsx', [
        ['title' => 'A/B:C', 'headings' => ['H1', 'H2'], 'rows' => [['=1+1', 5]]],
        ['title' => 'A/B:C', 'headings' => ['X'], 'rows' => []],
    ]);

    ob_start();
    $response->sendContent();
    $sheets = xlsxSheets((string) ob_get_clean());

    expect(array_keys($sheets))->toBe(['A B C', 'A B C 2'])
        ->and($sheets['A B C'][0])->toBe(['H1', 'H2'])
        ->and($sheets['A B C'][1])->toBe(['=1+1', 5]);
});

test('the contracts list downloads as an xlsx for whoever may export it', function () {
    $position = Position::factory()->create(['city_id' => $this->city->id]);
    $employee = Employee::factory()->create(['city_id' => $this->city->id]);
    Contract::factory()->create(['employee_id' => $employee->id, 'position_id' => $position->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);

    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('contracts.view', 'contracts.export'))->test('hr::contracts.index')->call('exportXlsx'),
        'contracts_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows[0][0])->toBe(__('hr_employees.fields.id'))
        ->and($rows[0])->toContain(__('hr_contracts.fields.contract_type_id'))
        ->and($rows)->toHaveCount(2)
        ->and($rows[1][1])->toBe($employee->name);

    Livewire::actingAs(xlsxUser('contracts.view'))->test('hr::contracts.index')->call('exportXlsx')->assertForbidden();
});

test('the positions list downloads as an xlsx for whoever may export it', function () {
    Position::factory()->create(['city_id' => $this->city->id, 'title_en' => 'Counsellor']);

    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('positions.view', 'positions.export'))->test('hr::positions.index')->call('exportXlsx'),
        'positions_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows[0][1])->toBe(__('hr_positions.fields.title_en'))
        ->and(collect($rows)->pluck(1))->toContain('Counsellor');

    Livewire::actingAs(xlsxUser('positions.view'))->test('hr::positions.index')->call('exportXlsx')->assertForbidden();
});

test('the centers list downloads as an xlsx for whoever may export it', function () {
    Center::factory()->create(['city_id' => $this->city->id, 'name_en' => 'Hope Center']);

    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('centers.view', 'centers.export'))->test('hr::settings.centers')->call('exportXlsx'),
        'centers_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows[0][2])->toBe(__('hr_settings.fields.name_en'))
        ->and(collect($rows)->pluck(2))->toContain('Hope Center');

    Livewire::actingAs(xlsxUser('centers.view'))->test('hr::settings.centers')->call('exportXlsx')->assertForbidden();
});

test('the cities tab downloads as an xlsx for whoever may export it', function () {
    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('project-basics.view', 'project-basics.export'))->test('hr::settings.cities')->call('exportXlsx'),
        'cities_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows[0][1])->toBe(__('hr_settings.fields.name_ar'))
        ->and($rows[0][3])->toBe(__('hr_settings.fields.slug'));

    Livewire::actingAs(xlsxUser('project-basics.view'))->test('hr::settings.cities')->call('exportXlsx')->assertForbidden();
});

test('each reference table tab downloads as an xlsx for whoever may export it', function (string $table) {
    $definition = ReferenceTables::get($table);

    match ($table) {
        'course-categories' => $definition['model']::query()->create(['name_en' => 'Leadership', 'name_ar' => 'القيادة']),
        'annual-leave-rules' => $definition['model']::query()->create(['years_of_volunteering' => 3, 'days' => 14, 'day_per_month' => 1.17]),
        'checklist-items' => $definition['model']::query()->create(['name' => 'ID copy', 'order' => 1]),
        default => $definition['model']::factory()->create(),
    };

    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('project-basics.view', 'project-basics.export'))->test('hr::settings.reference-table', ['table' => $table])->call('exportXlsx'),
        $table.'_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows[0])->toBe([__('hr_employees.fields.id'), ...array_map(fn (string $column): string => __('hr_settings.fields.'.$column), $definition['columns'])])
        ->and(count($rows))->toBeGreaterThanOrEqual(2);

    Livewire::actingAs(xlsxUser('project-basics.view'))->test('hr::settings.reference-table', ['table' => $table])->call('exportXlsx')->assertForbidden();
})->with(['departments', 'job-levels', 'leave-types', 'contract-types', 'course-categories', 'annual-leave-rules', 'checklist-items']);

test('the timesheets download as an xlsx with the print\'s selection and permission', function () {
    $employee = Employee::factory()->create(['city_id' => $this->city->id]);
    Contract::factory()->create([
        'employee_id' => $employee->id,
        'position_id' => Position::factory()->create(['city_id' => $this->city->id])->id,
        'weekly_hours' => 40,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'is_active' => true,
    ]);
    $import = AttendanceImport::query()->create(['file_name' => 'test.xls']);
    AttendancePunch::query()->create(['import_id' => $import->id, 'device_no' => (string) $employee->id, 'employee_id' => $employee->id, 'punched_at' => '2026-09-02 08:00:00']);

    for ($day = CarbonImmutable::create(2026, 9, 1); $day->month === 9; $day = $day->addDay()) {
        if (! in_array($day->dayOfWeek, [0, 6], true)) {
            AttendanceDayDecision::query()->updateOrCreate(['employee_id' => $employee->id, 'work_date' => $day->toDateString()], ['kind' => AttendanceDayDecision::WORKED]);
        }
    }

    $hr = xlsxUser('attendance.view-own', 'attendance.view');

    /** @var TestResponse $response */
    $response = $this->actingAs($hr)->get(route('hr.attendance.xlsx', ['month' => '2026-09']));
    $sheets = xlsxSheets($response->assertOk()->assertDownload('timesheets-2026-09.xlsx')->streamedContent());

    expect(array_keys($sheets))->toBe(['TS '.$employee->id, 'SUM '.$employee->id])
        ->and($sheets['TS '.$employee->id][4])->toContain(__('hr_attendance.form.day', [], 'ar'));

    $this->actingAs(User::factory()->create()->refresh())->get(route('hr.attendance.xlsx', ['month' => '2026-09']))->assertForbidden();
});

test('the activity report downloads as a multi-sheet xlsx for whoever may view the log', function () {
    $rows = Livewire::actingAs(xlsxUser('activity-log.view'))->test('pages::activity.index')->call('exportReportXlsx');

    $sheets = xlsxSheets(base64_decode((string) data_get($rows->effects, 'download.content')));

    expect($rows->effects['download']['name'])->toBe('activity_report_'.now()->format('Y-m-d').'.xlsx')
        ->and(array_keys($sheets))->toHaveCount(6)
        ->and($sheets[__('activity.report.title')][0])->toBe([__('activity.report.metric'), __('activity.report.value')]);

    Livewire::actingAs(xlsxUser())->test('pages::activity.index')->call('exportReportXlsx')->assertForbidden();
});

test('the old HR activity log downloads the filtered entries with full values for whoever may view the log', function () {
    $long = str_repeat('x', 300);
    $base = ['subject_type' => 'App\Models\Employee', 'subject_id' => 7, 'causer_id' => null, 'created_at' => '2025-03-01 10:00:00', 'updated_at' => '2025-03-01 10:00:00'];
    DB::table('hr_activity_log')->insert([
        [...$base, 'log_name' => 'employees', 'description' => 'updated', 'event' => 'updated', 'properties' => json_encode(['old' => ['note' => 'a'], 'attributes' => ['note' => $long]])],
        [...$base, 'log_name' => 'contracts', 'description' => 'created', 'event' => 'created', 'properties' => null],
    ]);

    $rows = downloadedRows(
        Livewire::actingAs(xlsxUser('activity-log.view'))->withQueryParams(['area' => 'employees'])->test('hr::activity.index')->call('exportXlsx'),
        'hr_activity_'.now()->format('Y-m-d').'.xlsx',
    );

    expect($rows)->toHaveCount(2)
        ->and($rows[1][3])->toBe('employees')
        ->and($rows[1][4])->toBe('Employee #7 · updated')
        ->and($rows[1][5])->toBe('note: a → '.$long);

    Livewire::actingAs(xlsxUser())->test('hr::activity.index')->assertForbidden();
});
