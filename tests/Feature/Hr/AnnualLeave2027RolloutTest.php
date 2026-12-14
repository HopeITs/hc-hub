<?php

use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Console\CompareAnnualLeave2027Command;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Leave\LeaveBalanceService;
use OpenSpout\Reader\XLSX\Reader;

/*
| The 2027 rollout (hc-hr L5): leaves:compare-2027 writes the comparison HR
| reviews without touching the database, and leaves:recalculate --new-rules
| applies exactly its figures to the contracts the new rules cover.
*/

const AL27R_ANNUAL = 1;
const AL27R_TRIAL = 3;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');
    Storage::fake('local');

    $this->seed(AnnualLeaveRuleSeeder::class);
    ContractType::query()->forceCreate(['id' => AL27R_ANNUAL, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوع']);
    ContractType::query()->forceCreate(['id' => AL27R_TRIAL, 'name_en' => 'Trial Volunteer Contract', 'name_ar' => 'عقد تطوع تجريبي']);

    foreach ([LeaveTypeCases::Annual, LeaveTypeCases::FullSick, LeaveTypeCases::HalfSick, LeaveTypeCases::Unpaid] as $id) {
        LeaveType::factory()->create(['id' => $id, 'base_days' => 12]);
    }

    $this->position = Position::factory()->create(['max_emp' => 50, 'exist_emp' => 0]);

    $this->employee = fn (array $attributes = []): Employee => Employee::factory()->create(['city_id' => $this->position->city_id, 'joined_at' => null, ...$attributes]);

    $this->contract = function (Employee $employee, int $typeId, string $start, string $end, bool $balance = true): Contract {
        $contract = Contract::query()->create([
            'employee_id' => $employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => $typeId,
            'type' => ContractTypeEnum::FullTime->value,
            'is_active' => $end >= '2026-12-09',
            'start_date' => $start,
            'end_date' => $end,
            'weekly_hours' => 40,
            'currency' => 1,
            'salary_per' => 1,
        ]);

        if ($balance) {
            app(LeaveBalanceService::class)->create($contract);
        }

        return $contract;
    };

    $this->setAnnualDays = fn (Contract $contract, float $days) => LeaveBalance::query()
        ->where('contract_id', $contract->id)->where('type_id', LeaveTypeCases::Annual)
        ->update(['deserved' => $days * $contract->work_hour_per_day]);

    $this->annualHours = fn (Contract $contract): float => (float) LeaveBalance::query()
        ->where('contract_id', $contract->id)->where('type_id', LeaveTypeCases::Annual)
        ->value('deserved');

    /** @return array<int, list<mixed>> the report's rows keyed by contract id */
    $this->report = function (): array {
        $this->artisan('leaves:compare-2027', ['--output' => 'reports/comparison.xlsx'])->assertSuccessful();

        $reader = new Reader;
        $reader->open(Storage::disk('local')->path('reports/comparison.xlsx'));
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $index => $row) {
                if ($index > 1) {
                    $values = $row->toArray();
                    $rows[(int) $values[3]] = $values;
                }
            }
        }

        $reader->close();

        return $rows;
    };
});

afterEach(fn () => Carbon::setTestNow());

test('the report shows E7 and E8 at their new figures', function () {
    $e7 = ($this->employee)();
    ($this->contract)($e7, AL27R_ANNUAL, '2021-01-01', '2023-12-31', false);
    $e7Contract = ($this->contract)($e7, AL27R_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->setAnnualDays)($e7Contract, 12);

    $e8 = ($this->employee)();
    ($this->contract)($e8, AL27R_ANNUAL, '2022-01-01', '2023-06-30', false);
    ($this->contract)($e8, AL27R_ANNUAL, '2025-07-01', '2026-12-31', false);
    $e8Contract = ($this->contract)($e8, AL27R_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->setAnnualDays)($e8Contract, 12);

    $rows = ($this->report)();

    // current, new, difference, tier, service months before, continuity
    foreach ([$e7Contract, $e8Contract] as $contract) {
        $row = $rows[$contract->id];
        expect([(float) $row[7], (float) $row[8], (float) $row[9], (string) $row[10], (int) $row[11], $row[13]])
            ->toBe([12.0, 18.0, 6.0, '18', 36, 'none']);
    }
});

test('the report writes nothing to the database', function () {
    $employee = ($this->employee)();
    ($this->contract)($employee, AL27R_ANNUAL, '2024-03-20', '2026-12-31', false);
    $contract = ($this->contract)($employee, AL27R_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->setAnnualDays)($contract, 12);
    $snapshot = fn (): array => LeaveBalance::query()->orderBy('id')->get(['id', 'deserved', 'used', 'amendment_offset'])->toArray();
    $before = $snapshot();

    expect((float) ($this->report)()[$contract->id][8])->toBe(17.5)
        ->and($snapshot())->toBe($before);
});

test('a contract starting before 2027 is neither in the report nor recalculated', function () {
    $old = ($this->contract)(($this->employee)(), AL27R_ANNUAL, '2026-06-01', '2026-12-31');
    ($this->setAnnualDays)($old, 3);

    expect(($this->report)())->not->toHaveKey($old->id);

    $this->artisan('leaves:recalculate', ['--new-rules' => true])->assertSuccessful();
    expect(($this->annualHours)($old))->toBe(24.0);
});

test('recalculate with the new rules applies the report figure, and a dry run writes nothing', function () {
    $employee = ($this->employee)();
    ($this->contract)($employee, AL27R_ANNUAL, '2024-03-20', '2026-12-31', false);
    $contract = ($this->contract)($employee, AL27R_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->setAnnualDays)($contract, 12);

    $this->artisan('leaves:recalculate', ['--new-rules' => true, '--dry-run' => true])->assertSuccessful();
    expect(($this->annualHours)($contract))->toBe(96.0);

    $this->artisan('leaves:recalculate', ['--new-rules' => true])->assertSuccessful();
    expect(($this->annualHours)($contract))->toBe(140.0)
        // E14: run again, the report shows no difference.
        ->and((float) ($this->report)()[$contract->id][9])->toBe(0.0);
});

test('a gap awaiting HR\'s decision and a joined_at that differs are noted', function () {
    $employee = ($this->employee)(['joined_at' => '2020-01-01']);
    ($this->contract)($employee, AL27R_TRIAL, '2027-01-01', '2027-03-31');
    $next = ($this->contract)($employee, AL27R_ANNUAL, '2027-05-16', '2027-12-31');

    $row = ($this->report)()[$next->id];

    expect($row[13])->toBe('undecided')
        ->and((int) $row[14])->toBe(45)
        ->and($row[15])->toContain("needs HR's carry/reset decision")
        ->and($row[15])->toContain('joined_at 2020-01-01 differs from first contract start 2027-01-01');
});

test('a chain shows what moves across', function () {
    $employee = ($this->employee)();
    $trial = ($this->contract)($employee, AL27R_TRIAL, '2027-01-01', '2027-03-31');
    LeaveBalance::query()->where('contract_id', $trial->id)->where('type_id', LeaveTypeCases::Annual)->update(['used' => 8]);
    $annual = ($this->contract)($employee, AL27R_ANNUAL, '2027-04-01', '2027-12-31');

    $row = ($this->report)()[$annual->id];

    expect($row[13])->toBe('chain')
        ->and((float) $row[12])->toBe(2.0)
        ->and((float) $row[8])->toBe(11.0);
});

test('the report carries no pay figure', function () {
    foreach (CompareAnnualLeave2027Command::HEADINGS as $heading) {
        expect($heading)->not->toMatch('/salary|pay|wage|amount/i');
    }
});
