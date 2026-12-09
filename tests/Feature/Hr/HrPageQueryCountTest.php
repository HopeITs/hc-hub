<?php

use App\Models\Activity;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\AttendanceImport;
use Modules\Hr\Models\AttendancePunch;
use Modules\Hr\Models\Badge;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Holiday;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Desk\HrPanels;

/*
| Query budgets of the HR pages (task 7.6). Each page is opened as a signed-in
| Super Admin over twenty-four people with contracts, leaves, punches and
| badges, so a per-row query shows up as a count that grows with the data. The
| ceilings sit a little above what each page needs today: a new per-row query
| fails the test instead of being found in production.
*/

/**
 * The SQL of every query a callback runs, in order.
 *
 * @return list<string>
 */
function queriesOf(callable $run): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $log;
}

/**
 * How often the most repeated query ran, with its numbers blurred: a query
 * that runs once per person shows up here as one run per person.
 *
 * @param  list<string>  $queries
 * @return array{times: int, sql: string}
 */
function mostRepeated(array $queries): array
{
    $counts = array_count_values(array_map(fn (string $sql): string => (string) preg_replace('/\d+/', 'N', $sql), $queries));
    arsort($counts);

    return ['times' => (int) (reset($counts) ?: 0), 'sql' => (string) key($counts)];
}

/**
 * Open a page several times: the first (cold) request's query count, the
 * median query count and wall time of all runs, and the most repeated query.
 *
 * @return array{cold: int, queries: int, ms: float, repeated: array{times: int, sql: string}}
 */
function measurePage(User $user, string $url, int $runs = 5): array
{
    $counts = [];
    $times = [];
    $repeated = ['times' => 0, 'sql' => ''];

    for ($i = 0; $i < $runs; $i++) {
        $start = microtime(true);
        $queries = queriesOf(fn () => test()->actingAs($user)->get($url)->assertOk());
        $times[] = (microtime(true) - $start) * 1000;
        $counts[] = count($queries);
        $repeated = $i === 0 ? mostRepeated($queries) : $repeated;
    }

    $cold = $counts[0];
    sort($counts);
    sort($times);

    return ['cold' => $cold, 'queries' => $counts[intdiv($runs, 2)], 'ms' => round($times[intdiv($runs, 2)], 1), 'repeated' => $repeated];
}

/**
 * Append the measurement to the file named by PERF_REPORT, when set.
 *
 * @param  array<string, mixed>  $measure
 */
function reportPage(string $name, array $measure): void
{
    $path = getenv('PERF_REPORT');

    if ($path !== false && $path !== '') {
        file_put_contents($path, $name."\t".($measure['cold'] ?? '')."\t".($measure['queries'] ?? '')."\t".($measure['ms'] ?? '')."\t".($measure['repeated']['times'] ?? '')."\t".($measure['repeated']['sql'] ?? '')."\n", FILE_APPEND);
    }
}

beforeEach(function () {
    $this->withoutVite();

    Activity::withoutRecording(function (): void {
        $city = City::factory()->create();
        $type = LeaveType::factory()->create();
        $positions = Position::factory()->count(4)->create(['city_id' => $city->id]);
        $import = AttendanceImport::query()->create(['file_name' => 'perf.xls']);

        Employee::factory()->count(24)->create(['city_id' => $city->id])->each(function (Employee $employee, int $i) use ($positions, $type, $import): void {
            $contract = Contract::factory()->create([
                'employee_id' => $employee->id,
                'position_id' => $positions[$i % 4]->id,
                'weekly_hours' => 40,
                'start_date' => now()->subYear()->toDateString(),
                'end_date' => now()->addMonths($i % 6 + 1)->toDateString(),
                'is_active' => true,
            ]);
            $balance = LeaveBalance::factory()->create(['contract_id' => $contract->id, 'type_id' => $type->id]);

            foreach ([LeaveRequestStatus::Pending, LeaveRequestStatus::Accepted] as $status) {
                LeaveRequest::factory()->create([
                    'leave_balance_id' => $balance->id,
                    'status' => $status->value,
                    'start_at' => now()->addDays($i % 5)->startOfDay(),
                    'end_at' => now()->addDays($i % 5 + 2)->startOfDay(),
                ]);
            }

            Badge::factory()->create(['employee_id' => $employee->id]);

            for ($day = 0; $day < 8; $day++) {
                AttendancePunch::query()->create([
                    'import_id' => $import->id,
                    'device_no' => (string) $employee->id,
                    'employee_id' => $employee->id,
                    'punched_at' => now()->startOfMonth()->addDays($day)->setTime(9, 5),
                ]);
            }
        });

        foreach ([3, 10, 20] as $offset) {
            Holiday::query()->create([
                'name_en' => 'Feast '.$offset, 'name_ar' => 'عيد '.$offset,
                'start_date' => now()->addDays($offset)->toDateString(), 'end_date' => now()->addDays($offset + 1)->toDateString(),
                'is_recurring' => false, 'scope' => Holiday::SCOPE_NATIONAL, 'kind' => Holiday::KIND_OFFICIAL,
            ]);
        }
    });

    $this->admin = userWithRole('Super Admin', Employee::query()->value('id'));
});

test('the Desk opens within its query budget', function () {
    $m = measurePage($this->admin, route('dashboard'));
    reportPage('desk', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});

test('every HR card of the Desk stays within its query budget and runs no query per row', function () {
    $total = 0;
    $over = [];

    foreach (array_keys(app(HrPanels::class)->cards()) as $id) {
        $queries = queriesOf(fn () => Livewire::actingAs($this->admin)->test('hr::desk.card', ['card' => $id])->assertOk());
        $repeated = mostRepeated($queries);
        $total += count($queries);
        reportPage('hr-card '.$id, ['cold' => count($queries), 'repeated' => $repeated]);

        if (count($queries) > 60 || $repeated['times'] > 5) {
            $over[$id] = count($queries).' queries, '.$repeated['times'].'x '.$repeated['sql'];
        }
    }

    reportPage('hr-cards total', ['cold' => $total]);

    expect($over)->toBe([]);
});

test('the employees list opens within its query budget', function () {
    $m = measurePage($this->admin, route('hr.employees.index'));
    reportPage('employees', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});

test('the attendance page opens within its query budget', function () {
    $m = measurePage($this->admin, route('hr.attendance.timesheets'));
    reportPage('attendance', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});

test('the leaves page opens within its query budget', function () {
    $m = measurePage($this->admin, route('hr.leave.index'));
    reportPage('leaves', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});

test('the team leaves page reads every work pattern in one query, not one per person', function () {
    $m = measurePage($this->admin, route('hr.leave.team'));
    reportPage('leaves team', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});

test('the Tracking tasks page opens within its query budget', function () {
    $m = measurePage($this->admin, route('tasks.index'));
    reportPage('tracking tasks', $m);

    expect($m['cold'])->toBeLessThanOrEqual(80)
        ->and($m['repeated']['times'])->toBeLessThanOrEqual(5, $m['repeated']['sql']);
});
