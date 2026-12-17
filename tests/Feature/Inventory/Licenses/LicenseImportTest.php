<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\License;
use Modules\Inventory\Support\Import\CsvReader;
use Modules\Inventory\Support\Import\LicenseImporter;
use Modules\Inventory\Support\Import\ValueMap;

/*
| inventory:import-licenses (I16 slice 2): the Kasper tab as a CSV becomes
| licences, idempotently on (legacy_source, legacy_row). The fixture is
| invented. No key, holder name or password-column value may reach the output,
| the activity log or any table but the encrypted key column.
*/

function licenseImportCsv(): string
{
    return base_path('tests/Fixtures/Inventory/licenses.csv');
}

/**
 * Runs the command and returns its exit code and everything it printed.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function licenseImportRun(string $path, array $options = []): array
{
    $code = Artisan::call('inventory:import-licenses', ['csv' => $path, ...$options]);

    return [$code, Artisan::output()];
}

/**
 * A throwaway CSV with the given text.
 */
function licenseImportTemp(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'lic');
    file_put_contents($path, $content);

    return $path;
}

beforeEach(function () {
    $this->city = City::factory()->create(['name_en' => 'Testville', 'slug' => 'TSV']);
    $this->program = Program::factory()->create(['name' => 'Alpha Program', 'code' => 'ALPHA']);
    $this->employee = Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'first_name_ar' => 'حامل', 'last_name_ar' => 'تجريبي']);
    Employee::factory()->count(2)->create(['first_name_en' => 'Twin', 'last_name_en' => 'Name']);
});

test('a dry run writes nothing and says so', function () {
    $activities = Activity::query()->count();

    [$code, $output] = licenseImportRun(licenseImportCsv(), ['--dry-run' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Dry run')
        ->and(License::query()->count())->toBe(0)
        ->and(Activity::query()->count())->toBe($activities);
});

test('a real run creates the rows with the key encrypted and no activity', function () {
    $activities = Activity::query()->count();

    [$code, $output] = licenseImportRun(licenseImportCsv());

    $first = License::query()->where('legacy_row', 2)->firstOrFail();
    $raw = DB::table('inventory_licenses')->where('legacy_row', 2)->value('license_key');

    expect($code)->toBe(0)
        ->and($output)->not->toContain('Dry run')
        ->and(License::query()->count())->toBe(6)
        ->and(Activity::query()->count())->toBe($activities)
        ->and($first->license_key)->toBe('TEST-KEY-0001')
        ->and($raw)->not->toBe('TEST-KEY-0001')
        ->and($raw)->not->toContain('TEST-KEY')
        ->and($first->legacy_source)->toBe('kasper');
});

test('a second run changes nothing', function () {
    licenseImportRun(licenseImportCsv());

    $before = DB::table('inventory_licenses')->orderBy('id')->get()->all();

    $this->travel(1)->hours();

    [$code] = licenseImportRun(licenseImportCsv());
    $report = app(LicenseImporter::class)->run(licenseImportCsv(), dryRun: false);

    expect($code)->toBe(0)
        ->and(DB::table('inventory_licenses')->orderBy('id')->get()->all())->toEqual($before)
        ->and($report->created)->toBe(0)
        ->and($report->skipped)->toBe(6);
});

test('the columns map to the licence fields', function () {
    licenseImportRun(licenseImportCsv());

    $row = fn (int $number): License => License::query()->where('legacy_row', $number)->firstOrFail();

    $one = $row(2);
    expect($one->product)->toBe('Kaspersky')
        ->and($one->program_id)->toBe($this->program->id)
        ->and($one->city_id)->toBe($this->city->id)
        ->and($one->employee_id)->toBe($this->employee->id)
        ->and($one->holder_label)->toBeNull()
        ->and($one->type)->toBe('Home')
        ->and($one->is_needed)->toBeTrue()
        ->and($one->expires_at->toDateString())->toBe('2020-01-15');

    $two = $row(3);
    expect($two->city_id)->toBe($this->city->id)
        ->and($two->employee_id)->toBeNull()
        ->and($two->holder_label)->toBe('Shared Desk')
        ->and($two->type)->toBe('Business')
        ->and($two->is_needed)->toBeFalse()
        ->and($two->expires_at->toDateString())->toBe('2999-01-01');

    $three = $row(4);
    expect($three->program_id)->toBe($this->program->id)
        ->and($three->city_id)->toBeNull()
        ->and($three->employee_id)->toBeNull()
        ->and($three->holder_label)->toBeNull()
        ->and($three->is_needed)->toBeTrue()
        ->and($three->expires_at)->toBeNull();

    $four = $row(5);
    expect($four->program_id)->toBeNull()
        ->and($four->is_needed)->toBeTrue()
        ->and($four->expires_at)->toBeNull();

    $ambiguous = $row(7);
    expect($ambiguous->employee_id)->toBeNull()
        ->and($ambiguous->holder_label)->toBe('Twin Name')
        ->and($ambiguous->is_needed)->toBeTrue()
        ->and($ambiguous->expires_at->toDateString())->toBe('2024-03-31');

    expect($row(8)->is_needed)->toBeFalse();
});

test('the report counts what was done, with no key or holder in it', function () {
    $report = app(LicenseImporter::class)->run(licenseImportCsv(), dryRun: false);

    expect($report->rowsRead)->toBe(10)
        ->and($report->created)->toBe(6)
        ->and($report->skipped)->toBe(0)
        ->and($report->invalid)->toBe(4)
        ->and($report->invalidExpired)->toBe(1)
        ->and($report->invalidActivated)->toBe(1)
        ->and($report->invalidOther)->toBe(1)
        ->and($report->datesUnreadable)->toBe(1)
        ->and($report->byProduct)->toBe(['Kaspersky' => 6])
        ->and($report->expired)->toBe(2)
        ->and($report->expiringSoon)->toBe(0)
        ->and($report->later)->toBe(1)
        ->and($report->noDate)->toBe(3)
        ->and($report->distinctKeys)->toBe(5)
        ->and($report->largestKeyGroup)->toBe(2)
        ->and($report->needed)->toBe(4)
        ->and($report->notNeeded)->toBe(2)
        ->and($report->needUnknown)->toBe(1)
        ->and($report->holdersMatched)->toBe(2)
        ->and($report->holdersLabelled)->toBe(2)
        ->and($report->holdersEmpty)->toBe(2)
        ->and($report->unmatchedCities)->toBe(['Nowhere' => 1])
        ->and($report->unmatchedPrograms)->toBe(['Unknown Project' => 1])
        ->and($report->droppedHeaders)->toBe(['Password'])
        ->and($report->emptyHeaders)->toBe(1)
        ->and($report->unknownHeaders)->toBe([]);
});

test('a row without a key, or with a status word in the key column, is counted invalid and not imported', function () {
    [, $output] = licenseImportRun(licenseImportCsv());

    expect(License::query()->whereIn('legacy_row', [6, 9, 10, 11])->exists())->toBeFalse()
        ->and($output)->toContain('No key: word "expired"')
        ->and($output)->not->toContain('Pendingword')
        ->and(License::query()->count())->toBe(6);
});

test('an unreadable date becomes null and is counted, a product column is used when filled', function () {
    $path = licenseImportTemp("product,key,expiry date\n,TEST-KEY-1,31/02/2030\nOther Av,TEST-KEY-2,soon\n");

    $report = app(LicenseImporter::class)->run($path, dryRun: false);

    expect($report->created)->toBe(2)
        ->and($report->datesUnreadable)->toBe(2)
        ->and($report->byProduct)->toBe(['Kaspersky' => 1, 'Other Av' => 1])
        ->and(License::query()->whereNotNull('expires_at')->count())->toBe(0)
        ->and(License::query()->where('product', 'Other Av')->count())->toBe(1);
});

test('the three date formats read and the windows are counted', function () {
    $today = now();
    $soon = $today->copy()->addDays(10);
    $path = licenseImportTemp("key,expiry date\nK1,".$today->copy()->subDay()->format('d/m/Y')."\nK2,".$soon->format('j/n/Y')."\nK3,".$today->copy()->addDays(90)->format('Y-m-d')."\nK4,\n");

    $report = app(LicenseImporter::class)->run($path, dryRun: false);

    expect($report->expired)->toBe(1)
        ->and($report->expiringSoon)->toBe(1)
        ->and($report->later)->toBe(1)
        ->and($report->noDate)->toBe(1)
        ->and($report->datesUnreadable)->toBe(0)
        ->and(License::query()->where('legacy_row', 3)->value('expires_at')->toDateString())->toBe($soon->toDateString());
});

test('the key column words map to a marker', function (string $sheet, ?string $marker) {
    expect(app(ValueMap::class)->keyMarker($sheet))->toBe($marker);
})->with([
    ['expired', 'expired'],
    [' EXPIRED ', 'expired'],
    ['منتهي', 'expired'],
    ['activated', 'activated'],
    ['مفعل', 'activated'],
    ['مفعّل', 'activated'],
    ['Pendingword', null],
]);

test('the inNeed? words map to is_needed', function (string $sheet, bool $needed, bool $known) {
    expect(app(ValueMap::class)->inNeed($sheet))->toBe(['needed' => $needed, 'known' => $known]);
})->with([
    ['yes', true, true],
    [' YES ', true, true],
    ['نعم', true, true],
    ['no', false, true],
    ['لا', false, true],
    ['', true, true],
    ['perhaps', true, false],
]);

test('the user column is read for the holder, the password column never is', function () {
    $path = licenseImportTemp("User,Password,PIN,key\nSome Person,pw-value,1234,K1\n");

    $reader = CsvReader::open($path, keep: ['user', 'password', 'pin']);

    expect($reader->headers())->toBe(['User', 'key'])
        ->and($reader->dropped())->toBe(['Password', 'PIN']);

    $plain = CsvReader::open($path);

    expect($plain->headers())->toBe(['key'])
        ->and($plain->dropped())->toBe(['User', 'Password', 'PIN']);
});

test('no key, holder or password value is printed or stored outside the encrypted column', function () {
    [, $output] = licenseImportRun(licenseImportCsv());
    [, $dryOutput] = licenseImportRun(licenseImportCsv(), ['--dry-run' => true]);

    $stored = json_encode([
        DB::table('inventory_licenses')->get()->map(fn (object $row): array => collect((array) $row)->except('license_key', 'holder_label')->all()),
        DB::table('activities')->get(),
    ], JSON_UNESCAPED_UNICODE);

    foreach (['TEST-KEY', 's3cr3t-pw'] as $secret) {
        expect($stored)->not->toContain($secret);
    }

    foreach ([$output, $dryOutput] as $printed) {
        foreach (['TEST-KEY', 's3cr3t-pw', 'Test Holder', 'Shared Desk', 'Twin Name', 'Pendingword'] as $secret) {
            expect($printed)->not->toContain($secret);
        }

        expect($printed)->toContain('Nowhere')->toContain('Unknown Project')->toContain('Columns not read: Password');
    }
});

test('a missing file fails with a clear message', function () {
    $path = base_path('tests/Fixtures/Inventory/does-not-exist.csv');

    [$code, $output] = licenseImportRun($path);

    expect($code)->toBe(1)
        ->and($output)->toContain('Cannot read '.$path)
        ->and(License::query()->count())->toBe(0);
});
