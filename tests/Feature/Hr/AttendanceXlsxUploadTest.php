<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Http\Controllers\Attendance\AttendanceUploadController;
use Modules\Hr\Models\AttendancePunch;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Attendance\DeviceReportReader;
use Modules\Hr\Support\Attendance\UnreadableReport;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Spatie\Permission\Models\Permission;

/*
| The attendance report may also arrive as a modern .xlsx workbook (read with openspout); an .xls
| that Excel opened and saved again stays unsupported, with a clear message.
*/

/**
 * An .xlsx file holding the given sheets: name => rows.
 *
 * @param  array<string, list<list<mixed>>>  $sheets
 */
function attendanceWorkbook(array $sheets): string
{
    $path = tempnam(sys_get_temp_dir(), 'att').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $first = true;

    foreach ($sheets as $name => $rows) {
        $first ? $writer->getCurrentSheet()->setName($name) : $writer->addNewSheetAndMakeItCurrent()->setName($name);
        $first = false;

        foreach ($rows as $row) {
            // A real date cell carries a date format, as Excel writes it.
            $writer->addRow(new Row(array_map(
                fn (mixed $value): Cell => Cell::fromValue($value, $value instanceof DateTimeInterface ? (new Style)->withFormat('dd/mm/yyyy hh:mm') : null),
                $row,
            )));
        }
    }

    $writer->close();

    return $path;
}

test('the reader reads the sheet with the report columns of an .xlsx and skips rows it cannot read', function () {
    $path = attendanceWorkbook([
        'Notes' => [['nothing here']],
        'Report' => [
            ['AC-No.', 'Name', 'Time'],
            [8, 'x', '01/09/2026 09:02'],
            [8, 'x', new DateTimeImmutable('2026-09-01 20:30:00')],
            [11, 'y', 'not a time'],
        ],
    ]);

    $report = app(DeviceReportReader::class)->read($path);

    expect($report['punches'])->toHaveCount(2)
        ->and($report['invalid'])->toBe(1)
        ->and($report['punches'][0]['device_no'])->toBe('8')
        ->and($report['punches'][0]['at']->format('Y-m-d H:i'))->toBe('2026-09-01 09:02')
        ->and($report['punches'][1]['at']->format('Y-m-d H:i'))->toBe('2026-09-01 20:30');
});

test('an .xls that Excel saved again is still refused with the workbook message', function () {
    $legacy = tempnam(sys_get_temp_dir(), 'att').'.xls';
    file_put_contents($legacy, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 64));

    app(DeviceReportReader::class)->read($legacy);
})->throws(UnreadableReport::class, 'hr_attendance.upload.workbook');

test('the upload form accepts an .xlsx report, previews it and imports it', function () {
    foreach (['attendance.view-own', 'attendance.view', 'attendance.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $city = City::factory()->create();
    $employee = Employee::factory()->create(['city_id' => $city->id]);
    Contract::factory()->create([
        'employee_id' => $employee->id,
        'position_id' => Position::factory()->create(['city_id' => $city->id])->id,
        'weekly_hours' => 40,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'is_active' => true,
    ]);
    $hr = User::factory()->role('HR-'.strtoupper($city->slug))->create();
    $hr->givePermissionTo(['attendance.view-own', 'attendance.view', 'attendance.manage']);
    $hr = $hr->refresh();

    Storage::fake(AttendanceUploadController::DISK);
    $path = attendanceWorkbook(['Report' => [
        ['AC-No', 'Name', 'Time'],
        [$employee->id, 'x', '07/09/2026 08:55'],
        [$employee->id, 'x', '07/09/2026 17:10'],
    ]]);

    $response = $this->actingAs($hr)->post(route('hr.attendance.upload.store'), ['report' => new UploadedFile($path, 'report.xlsx', null, null, true)])->assertRedirect();
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    Livewire::actingAs($hr)->withQueryParams(['report' => $query['report']])->test('hr::attendance.upload')
        ->assertHasNoErrors()
        ->assertSet('preview.total', 2)
        ->assertSet('preview.unmatched', 0)
        ->call('import');

    expect(AttendancePunch::query()->where('employee_id', $employee->id)->count())->toBe(2);
});
