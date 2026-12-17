<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\Import\CsvReader;
use Modules\Inventory\Support\Import\HolderResolver;
use Modules\Inventory\Support\Import\SimLineImporter;
use Modules\Inventory\Support\Import\ValueMap;

/*
| inventory:import-sims (I15 slice 2): the "Numbers" tab as a CSV becomes SIM
| lines and plans, idempotently on the number. The fixture is invented; the
| registered-to name columns and the PIN column must reach no table, no
| activity row and no line of output.
*/

function simImportCsv(): string
{
    return base_path('tests/Fixtures/Inventory/sims.csv');
}

/**
 * Runs the command and returns its exit code and everything it printed.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function simImportRun(string $path, array $options = []): array
{
    $code = Artisan::call('inventory:import-sims', ['csv' => $path, ...$options]);

    return [$code, Artisan::output()];
}

/**
 * A throwaway CSV with the given text.
 */
function simImportTemp(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'sims');
    file_put_contents($path, $content);

    return $path;
}

beforeEach(function () {
    $this->city = City::factory()->create(['name_en' => 'Testville', 'slug' => 'TSV']);
    $this->national = City::factory()->create(['name_en' => 'Syria', 'slug' => City::NATIONAL_SLUG]);
    $this->center = Center::factory()->create(['city_id' => $this->city->id, 'name_en' => 'Test Centre One']);
    $this->employee = Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'first_name_ar' => 'حامل', 'last_name_ar' => 'تجريبي']);
});

test('a dry run writes nothing and says so', function () {
    [$code, $output] = simImportRun(simImportCsv(), ['--dry-run' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Dry run')
        ->and(SimLine::query()->count())->toBe(0)
        ->and(SimPlan::query()->count())->toBe(0);
});

test('a real run creates the lines with normalised numbers, operators, statuses, plans and notes', function () {
    $activities = Activity::query()->count();

    [$code, $output] = simImportRun(simImportCsv());

    $line = fn (string $number): SimLine => SimLine::query()->where('number', $number)->with('plan')->firstOrFail();

    expect($code)->toBe(0)
        ->and($output)->not->toContain('Dry run')
        ->and(SimLine::query()->count())->toBe(7)
        ->and(SimLine::query()->orderBy('number')->pluck('number')->all())->toBe(['0933000001', '0933000004', '0933000007', '0933000008', '0933000009', '0933000010', '0944000002'])
        ->and(Activity::query()->count())->toBe($activities);

    $first = $line('0933000001');

    expect($first->operator)->toBe('syriatel')
        ->and($first->status)->toBe(SimStatus::Active)
        ->and($first->account_name)->toBe('Acme Co')
        ->and($first->city_id)->toBe($this->city->id)
        ->and($first->center_id)->toBe($this->center->id)
        ->and($first->employee_id)->toBe($this->employee->id)
        ->and($first->holder_label)->toBeNull()
        ->and($first->credit_limit)->toBe('5000.00')
        ->and($first->balance)->toBe('12.50')
        ->and($first->plan->name)->toBe('ميكس 4')
        ->and($first->plan->operator)->toBe('syriatel')
        ->and($first->plan->minutes)->toBe('600 min')
        ->and($first->plan->sms)->toBe('600 sms')
        ->and($first->plan->data)->toBe('20 GB')
        ->and($first->plan->is_active)->toBeTrue()
        ->and($first->plan->price)->toBeNull()
        ->and($first->notes)->toBeNull();

    $second = $line('0944000002');

    expect($second->operator)->toBe('mtn')
        ->and($second->status)->toBe(SimStatus::Hybrid)
        ->and($second->city_id)->toBe($this->city->id)
        ->and($second->center_id)->toBeNull()
        ->and($second->employee_id)->toBeNull()
        ->and($second->holder_label)->toBe('Shared Desk')
        ->and($second->credit_limit)->toBe('5000.00')
        ->and($second->balance)->toBe('-3.00')
        ->and($second->plan->name)->toBe('منوعة 2')
        ->and($second->plan->operator)->toBe('mtn')
        ->and($second->plan->data)->toBe('6 GB')
        ->and($second->plan->sms)->toBe('400 sms')
        ->and($second->plan->minutes)->toBe('400 min')
        ->and($second->notes)->toBe("edit note\nsecond note");

    $suspended = $line('0933000004');

    expect($suspended->status)->toBe(SimStatus::Suspended)
        ->and($suspended->operator)->toBe('syriatel')
        ->and($suspended->city_id)->toBeNull()
        ->and($suspended->plan_id)->toBeNull()
        ->and($suspended->credit_limit)->toBeNull()
        ->and($suspended->notes)->toBe('لا يوجد باقات مفعلة');

    $cancelled = $line('0933000007');

    expect($cancelled->status)->toBe(SimStatus::Cancelled)
        ->and($cancelled->plan->name)->toBe('ميكس 2')
        ->and($cancelled->plan->data)->toBe('1.5 GB')
        ->and($cancelled->notes)->toBe("عرض خاص\nx");

    expect($line('0933000009')->plan_id)->toBe($first->plan_id)
        ->and($line('0933000010')->status)->toBe(SimStatus::Hybrid)
        ->and($line('0933000010')->credit_limit)->toBe('15000.00')
        ->and($line('0933000010')->balance)->toBe('1200.50')
        ->and(SimPlan::query()->count())->toBe(3);
});

test('the report counts what was done and what needs a person, with no personal value in it', function () {
    $report = app(SimLineImporter::class)->run(simImportCsv(), dryRun: false);

    expect($report->rowsRead)->toBe(10)
        ->and($report->created)->toBe(7)
        ->and($report->updated)->toBe(0)
        ->and($report->skipped)->toBe(0)
        ->and($report->createdByStatus)->toBe(['active' => 3, 'hybrid' => 2, 'suspended' => 1, 'cancelled' => 1])
        ->and($report->invalidNumbers)->toBe(1)
        ->and($report->duplicatesInFile)->toBe(1)
        ->and($report->needsReview)->toBe(1)
        ->and($report->unmatchedHolders)->toBe(2)
        ->and($report->unmatchedCities)->toBe(['Nowhere' => 1])
        ->and($report->unmatchedCenters)->toBe(['Unknown Hall' => 2])
        ->and($report->plansCreated)->toBe(3)
        ->and($report->planTextKept)->toBe(2)
        ->and($report->creditUnreadable)->toBe(1)
        ->and($report->operatorMismatches)->toBe(1)
        ->and($report->registeredNameRows)->toBe(1)
        ->and($report->droppedHeaders)->toBe(['PIN'])
        ->and($report->unknownHeaders)->toBe(['Colour']);
});

test('running the same file twice changes nothing', function () {
    simImportRun(simImportCsv());

    $before = SimLine::query()->orderBy('id')->get()->map->getAttributes()->all();
    $plans = SimPlan::query()->count();

    $this->travel(1)->hours();

    [$code, $output] = simImportRun(simImportCsv());
    $report = app(SimLineImporter::class)->run(simImportCsv(), dryRun: false);

    expect($code)->toBe(0)
        ->and(SimLine::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($before)
        ->and(SimPlan::query()->count())->toBe($plans)
        ->and($report->created)->toBe(0)
        ->and($report->updated)->toBe(0)
        ->and($report->skipped)->toBe(7)
        ->and($report->plansCreated)->toBe(0);
});

test('the registered-to name columns and the PIN column are stored and printed nowhere', function () {
    [, $output] = simImportRun(simImportCsv());
    [, $dryOutput] = simImportRun(simImportCsv(), ['--dry-run' => true]);

    $stored = json_encode([
        DB::table('inventory_sim_lines')->get(), DB::table('inventory_sim_plans')->get(), DB::table('activities')->get(),
    ], JSON_UNESCAPED_UNICODE);

    foreach (['Zedmund', 'Quillbert', 'Orsonel', '7391'] as $secret) {
        expect($stored)->not->toContain($secret)
            ->and($output)->not->toContain($secret)
            ->and($dryOutput)->not->toContain($secret);
    }

    foreach (['933000001', 'Test Holder One', 'Shared Desk'] as $personal) {
        expect($output)->not->toContain($personal);
    }

    expect($output)->toContain('Unknown Hall')->toContain('Nowhere');
});

test('an employee is matched by exact name, an unmatched or ambiguous name is kept as the label', function () {
    Employee::factory()->count(2)->create(['first_name_en' => 'Twin', 'last_name_en' => 'Name']);

    $resolver = app(HolderResolver::class);

    expect($resolver->resolve('  test   HOLDER one '))->toBe($this->employee->id)
        ->and($resolver->resolve('حامل تجريبي'))->toBe($this->employee->id)
        ->and($resolver->resolve('Twin Name'))->toBeNull()
        ->and($resolver->resolve('Nobody Here'))->toBeNull()
        ->and($resolver->resolve(''))->toBeNull();
});

test('the sheet status values map case-insensitively, with spaces around the hyphen', function (string $sheet, ?SimStatus $status) {
    expect(app(ValueMap::class)->simStatus($sheet))->toBe($status);
})->with([
    ['فعال', SimStatus::Active],
    [' فعال ', SimStatus::Active],
    ['فعال-هجين', SimStatus::Hybrid],
    ['فعال - هجين', SimStatus::Hybrid],
    ['ايقاف مؤقت', SimStatus::Suspended],
    ['ملغى', SimStatus::Cancelled],
    ['', null],
    ['something else', null],
]);

test('the reader drops credential and empty columns before any row is built, and reads quoted newlines', function () {
    $path = simImportTemp("\xEF\xBB\xBFالرقم , Password ,pin,PUK,User Name,كلمة السر,الرمز السري,,Other\n933000001,s1,s2,s3,s4,s5,s6,s7,\"line one\nline two\"\n");

    $reader = CsvReader::open($path);
    $rows = iterator_to_array($reader->rows());

    expect($reader->headers())->toBe(['الرقم', 'Other'])
        ->and($reader->dropped())->toBe(['Password', 'pin', 'PUK', 'User Name', 'كلمة السر', 'الرمز السري'])
        ->and($rows)->toBe([2 => ['الرقم' => '933000001', 'Other' => "line one\nline two"]]);
});

test('a city that is the national scope, or no city at all, leaves the line without one', function () {
    $header = "الرقم,city,حالة الخط\n";
    $path = simImportTemp($header."933000001,Syria,فعال\n933000002,SYR,فعال\n933000003,,فعال\n933000004,TESTVILLE,فعال\n");

    simImportRun($path);

    expect(SimLine::query()->where('number', '0933000001')->value('city_id'))->toBeNull()
        ->and(SimLine::query()->where('number', '0933000002')->value('city_id'))->toBeNull()
        ->and(SimLine::query()->where('number', '0933000003')->value('city_id'))->toBeNull()
        ->and(SimLine::query()->where('number', '0933000004')->value('city_id'))->toBe($this->city->id);
});

test('a missing file fails with a clear message', function () {
    [$code, $output] = simImportRun(base_path('tests/Fixtures/Inventory/does-not-exist.csv'));

    expect($code)->toBe(1)
        ->and($output)->toContain('Cannot read')
        ->and(SimLine::query()->count())->toBe(0);
});
