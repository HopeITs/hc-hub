<?php

use Database\Seeders\AnnualLeaveRuleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Contracts\SaveContract;
use Modules\Hr\Actions\Contracts\TerminateContract;
use Modules\Hr\Enums\ContractPlace;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Enums\Currency;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Enums\PayMode;
use Modules\Hr\Enums\SalaryPer;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Leave\LeaveBalanceService;
use Modules\Hr\Support\Leave\LeaveEligibility;
use Modules\Hr\Support\Leave\LeaveFormat;
use Spatie\Permission\Models\Permission;

/*
| The 2027 annual leave rules (hc-hr docs/annual-leave-2027-tasks-ar.md, L2):
| LeaveBalanceService prices a contract starting from 2027 with the
| calculator. Each E-number is that document's acceptance example, with its
| exact figure. Ported from hc-hr's LeaveBalanceService2027Test.
*/

const AL27_ANNUAL = 1;
const AL27_TRIAL = 3;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');

    $this->seed(AnnualLeaveRuleSeeder::class);
    ContractType::query()->forceCreate(['id' => AL27_ANNUAL, 'name_en' => 'Volunteer Contract', 'name_ar' => 'عقد تطوع']);
    ContractType::query()->forceCreate(['id' => AL27_TRIAL, 'name_en' => 'Trial Volunteer Contract', 'name_ar' => 'عقد تطوع تجريبي']);

    foreach ([LeaveTypeCases::Annual, LeaveTypeCases::FullSick, LeaveTypeCases::HalfSick, LeaveTypeCases::Unpaid] as $id) {
        LeaveType::factory()->create(['id' => $id, 'base_days' => 12]);
    }

    $this->position = Position::factory()->create(['max_emp' => 20, 'exist_emp' => 0]);
    $this->employee = Employee::factory()->create(['city_id' => $this->position->city_id]);

    $this->unsaved = fn (string $start, string $end, int $typeId = AL27_ANNUAL, int $weeklyHours = 40): Contract => new Contract([
        'employee_id' => $this->employee->id,
        'position_id' => $this->position->id,
        'contract_type_id' => $typeId,
        'type' => ContractTypeEnum::FullTime->value,
        'is_active' => true,
        'start_date' => $start,
        'end_date' => $end,
        'weekly_hours' => $weeklyHours,
        'currency' => 1,
        'salary_per' => 1,
    ]);

    $this->persist = function (Contract $contract, bool $withBalance = true): Contract {
        $contract->save();

        if ($withBalance) {
            app(LeaveBalanceService::class)->create($contract);
        }

        return $contract;
    };

    /** A contract on file before 2027, with no balance unless asked. */
    $this->history = function (string $start, string $end, bool $withBalance = false): Contract {
        $contract = ($this->persist)(($this->unsaved)($start, $end), $withBalance);
        $contract->update(['is_active' => false]);

        return $contract;
    };

    $this->contract = fn (int $typeId, string $start, string $end, int $weeklyHours = 40): Contract => ($this->persist)(($this->unsaved)($start, $end, $typeId, $weeklyHours));

    $this->balance = fn (Contract $contract): LeaveBalance => LeaveBalance::query()
        ->where('contract_id', $contract->id)
        ->where('type_id', LeaveTypeCases::Annual)
        ->firstOrFail();

    $this->hours = fn (Contract $contract): float => (float) ($this->balance)($contract)->deserved;
    $this->days = fn (Contract $contract): float => ($this->hours)($contract) / $contract->work_hour_per_day;
    $this->useDays = fn (Contract $contract, float $days) => ($this->balance)($contract)->update(['used' => $days * $contract->work_hour_per_day]);
});

afterEach(fn () => Carbon::setTestNow());

test('E1–E4: unbroken service up to a 2027 contract is priced like HR\'s spreadsheet', function (string $joined, float $days) {
    ($this->history)($joined, '2026-12-31');

    expect(($this->days)(($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31')))->toBe($days);
})->with([
    'E1 joined 2025' => ['2025-01-01', 14.0],
    'E2 joined August 2022' => ['2022-08-01', 19.0],
    'E3 joined July 2020' => ['2020-07-14', 23.0],
    'E4 joined March 2024' => ['2024-03-20', 17.5],
]);

test('E16: E4 on a seven-hour day keeps the half hour', function () {
    ($this->history)('2024-03-20', '2026-12-31');

    expect(($this->hours)(($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31', 35)))->toBe(122.5);
});

test('E7: service before a long interruption still counts, and nothing moves across', function () {
    $old = ($this->history)('2021-01-01', '2023-12-31');
    app(LeaveBalanceService::class)->create($old);
    $oldHours = ($this->hours)($old);

    expect(($this->days)(($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31')))->toBe(18.0)
        ->and(($this->hours)($old))->toBe($oldHours);
});

test('E8: the months of an interruption are not seniority', function () {
    ($this->history)('2022-01-01', '2023-06-30');
    ($this->history)('2025-07-01', '2026-12-31');

    expect(($this->days)(($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31')))->toBe(18.0);
});

test('E9: a trial then its annual contract carry what is left', function () {
    $trial = ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    expect(($this->days)($trial))->toBe(3.0);
    ($this->useDays)($trial, 1);

    expect(($this->days)(($this->contract)(AL27_ANNUAL, '2027-04-01', '2027-12-31')))->toBe(11.0);
});

test('E10: a trial ended mid-March prices March once', function () {
    $trial = ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    $trial->update(['terminated_at' => '2027-03-15', 'is_active' => false]);
    app(LeaveBalanceService::class)->update($trial);
    expect(($this->days)($trial))->toBe(2.5);

    expect(($this->days)(($this->contract)(AL27_ANNUAL, '2027-03-16', '2027-12-31')))->toBe(12.0);
});

test('E11: a twenty-day gap continues without asking', function () {
    ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    $next = ($this->unsaved)('2027-04-21', '2027-12-31');

    $continuity = app(LeaveBalanceService::class)->continuityWith($next);

    expect($continuity['gapDays'])->toBe(20)
        ->and($continuity['needsChoice'])->toBeFalse()
        ->and(($this->days)(($this->persist)($next)))->toBe(12.0);
});

test('E12: a forty-five-day gap asks, and carry continues the chain', function () {
    ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    $next = ($this->unsaved)('2027-05-16', '2027-12-31');

    $continuity = app(LeaveBalanceService::class)->continuityWith($next);
    expect($continuity['gapDays'])->toBe(45)->and($continuity['needsChoice'])->toBeTrue();

    $next->forceFill(['leave_carry_over' => 'carry']);

    // 3 left of the trial + May–December (8).
    expect(app(LeaveBalanceService::class)->previewAnnual($next))->toBe(11.0)
        ->and(($this->days)(($this->persist)($next)))->toBe(11.0);
});

test('E12: a forty-five-day gap with reset carries nothing', function () {
    ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    $next = ($this->unsaved)('2027-05-16', '2027-12-31')->forceFill(['leave_carry_over' => 'reset']);

    expect(app(LeaveBalanceService::class)->previewAnnual($next))->toBe(8.0)
        ->and(($this->days)(($this->persist)($next)))->toBe(8.0);
});

test('a previous contract of another year never asks', function () {
    ($this->history)('2026-01-01', '2026-10-31', true);

    expect(app(LeaveBalanceService::class)->continuityWith(($this->unsaved)('2027-01-01', '2027-12-31'))['needsChoice'])->toBeFalse();
});

test('E14: recalculating twice changes nothing', function () {
    $trial = ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
    ($this->useDays)($trial, 1);
    $annual = ($this->contract)(AL27_ANNUAL, '2027-04-01', '2027-12-31');

    app(LeaveBalanceService::class)->update($annual);
    app(LeaveBalanceService::class)->update($annual);
    app(LeaveBalanceService::class)->update($trial);

    expect(($this->days)($annual))->toBe(11.0)->and(($this->days)($trial))->toBe(3.0);
});

test('E15: a contract starting in 2026 keeps the current pricing', function () {
    // The current path: round(6.97 months × 1 day) = 7 days of 8 hours.
    expect(($this->hours)(($this->contract)(AL27_ANNUAL, '2026-06-01', '2026-12-31')))->toBe(56.0);
});

test('the preview shows the figure create writes', function () {
    ($this->history)('2024-03-20', '2026-12-31');
    $unsaved = ($this->unsaved)('2027-01-01', '2027-12-31');

    expect(app(LeaveBalanceService::class)->previewAnnual($unsaved))->toBe(17.5)
        ->and(($this->days)(($this->persist)($unsaved)))->toBe(17.5);
});

test('an amendment offset survives a recalculation', function () {
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->balance)($contract)->update(['deserved' => 96 + 4.5, 'amendment_offset' => 4.5]);

    app(LeaveBalanceService::class)->update($contract);

    $balance = ($this->balance)($contract);
    expect((float) $balance->deserved)->toBe(100.5)->and((float) $balance->amendment_offset)->toBe(4.5);
});

test('E5: a September notice leaves seventeen days of accrual', function () {
    ($this->history)('2020-01-01', '2026-12-31');
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');

    $contract->forceFill(['leave_notice_at' => '2027-09-15'])->save();
    app(LeaveBalanceService::class)->update($contract);

    expect(($this->days)($contract))->toBe(17.0);
});

test('E6: a July notice leaves thirteen days, and clearing it restores the accrual', function () {
    ($this->history)('2020-01-01', '2026-12-31');
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');
    $service = app(LeaveBalanceService::class);

    $contract->update(['leave_notice_at' => '2027-07-15']);
    $service->update($contract);
    expect(($this->days)($contract))->toBe(13.0);

    $contract->update(['leave_notice_at' => null]);
    $service->update($contract);
    expect(($this->days)($contract))->toBe(24.0);
});

test('ending a contract with a notice date stops the accrual there, and the date may not pass the end', function () {
    ($this->history)('2020-01-01', '2026-12-31');
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');
    $hr = User::factory()->role('HR-SYR')->create();
    $hr->givePermissionTo(Permission::findOrCreate('contracts.view', 'web'), Permission::findOrCreate('contracts.update', 'web'));
    $reasonId = DB::table('termination_reasons')->insertGetId(['title_en' => 'Resigned', 'title_ar' => 'استقالة', 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => app(TerminateContract::class)->handle($contract->fresh(), ['terminated_at' => '2027-09-30', 'termination_reason_id' => $reasonId, 'leave_notice_at' => '2027-10-15'], $hr->fresh()))
        ->toThrow(ValidationException::class);

    app(TerminateContract::class)->handle($contract->fresh(), ['terminated_at' => '2027-10-15', 'termination_reason_id' => $reasonId, 'leave_notice_at' => '2027-09-15'], $hr->fresh());

    expect($contract->fresh()->leave_notice_at->toDateString())->toBe('2027-09-15')
        ->and(($this->days)($contract->fresh()))->toBe(17.0);
});

test('under a notice annual leave is refused from its date, and may not run past it', function () {
    Carbon::setTestNow('2027-03-01 10:00:00');
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');
    $eligibility = app(LeaveEligibility::class);
    $balance = fn () => ($this->balance)($contract->fresh());

    expect($eligibility->annualNoticeReason($balance()))->toBeNull();

    $contract->forceFill(['leave_notice_at' => '2027-05-01'])->save();
    expect($eligibility->annualNoticeReason($balance(), Carbon::parse('2027-04-30')))->toBeNull()
        ->and($eligibility->annualNoticeReason($balance(), Carbon::parse('2027-05-02')))->toBe(LeaveEligibility::REASON_ANNUAL_NOTICE_PERIOD);

    Carbon::setTestNow('2027-05-01 09:00:00');
    expect($eligibility->annualNoticeReason($balance()))->toBe(LeaveEligibility::REASON_ANNUAL_NOTICE_SUBMITTED)
        ->and($eligibility->reasonAgainst($this->employee, $balance()))->toBe(LeaveEligibility::REASON_ANNUAL_NOTICE_SUBMITTED);
});

test('annual leave used past what is earned shows nothing left, never a debt', function () {
    $contract = ($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31');
    ($this->useDays)($contract, 40);

    expect(app(LeaveEligibility::class)->remainingHours(($this->balance)($contract)))->toBe(0.0);
});

describe('the carry-over choice after a gap of more than 30 days (L4)', function () {
    beforeEach(function () {
        $this->hr = User::factory()->role('HR-SYR')->create();
        $this->hr->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), ['contracts.view', 'contracts.create', 'contracts.update']));
        $this->hr = $this->hr->fresh();

        $this->trial = ($this->contract)(AL27_TRIAL, '2027-01-01', '2027-03-31');
        $this->trial->update(['is_active' => false]);

        $this->form = fn (array $overrides = []): array => $overrides + [
            'employee_id' => $this->employee->id,
            'position_id' => $this->position->id,
            'contract_type_id' => AL27_ANNUAL,
            'type' => ContractTypeEnum::FullTime->value,
            'place' => ContractPlace::Onsite->value,
            'is_active' => true,
            'start_date' => '2027-05-16',
            'end_date' => '2027-12-31',
            'weekly_hours' => 40,
            'schedule_mode' => ScheduleMode::Fixed->value,
            'work_hours_from' => '08:00',
            'work_hours_to' => '16:00',
            'pay_mode' => PayMode::Fixed->value,
            'currency' => Currency::USD->value,
            'salary' => '500',
            'salary_per' => SalaryPer::Month->value,
        ];
    });

    test('saving needs the answer, and carry brings the unused trial leave across', function () {
        expect(fn () => app(SaveContract::class)->handle(null, ($this->form)(), [], $this->hr))
            ->toThrow(ValidationException::class, __('hr_contracts.leave_carry_over.required'));

        $saved = app(SaveContract::class)->handle(null, ($this->form)(['leave_carry_over' => 'carry']), [], $this->hr);

        expect($saved->leave_carry_over)->toBe('carry')
            ->and(($this->days)($saved))->toBe(11.0);
    });

    test('no question, no answer kept: a short gap stores none', function () {
        $saved = app(SaveContract::class)->handle(null, ($this->form)(['start_date' => '2027-04-10', 'leave_carry_over' => 'reset']), [], $this->hr);

        expect($saved->leave_carry_over)->toBeNull();
    });

    test('the contract form asks the question with the leave left to carry', function () {
        Livewire::actingAs($this->hr)->test('hr::contracts.form')
            ->set('form.employee_id', (string) $this->employee->id)
            ->set('form.start_date', '2027-05-16')
            ->assertSeeHtml('data-leave-carry-over')
            ->assertSee(__('hr_contracts.leave_carry_over.carry', ['days' => '3']))
            ->set('form.start_date', '2027-04-10')
            ->assertDontSeeHtml('data-leave-carry-over');
    });

    test('renewing as is never copies the source answer onto the next contract', function () {
        $answered = app(SaveContract::class)->handle(null, ($this->form)(['leave_carry_over' => 'reset']), [], $this->hr);

        $renewed = app(SaveContract::class)->renewAsIs($answered->fresh(), '2028-01-01', '2028-12-31', $this->hr);

        expect($renewed->leave_carry_over)->toBeNull();
    });
});

describe('showing the 2027 figures (L6)', function () {
    test('the contract form previews the annual leave and explains a 2027 figure', function () {
        ($this->history)('2024-03-20', '2026-12-31');
        $hr = User::factory()->role('HR-SYR')->create();
        $hr->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), ['contracts.view', 'contracts.create']));

        Livewire::actingAs($hr->fresh())->test('hr::contracts.form')
            ->set('form.employee_id', (string) $this->employee->id)
            ->set('form.contract_type_id', (string) AL27_ANNUAL)
            ->set('form.start_date', '2027-01-01')
            ->set('form.end_date', '2027-12-31')
            ->assertSeeHtml('data-annual-preview')
            ->assertSee('17½')
            ->assertSee('34 months of service, tier 14 days until February, then 18');
    });

    test('a 2027 balance with half a day over reads "17½ days"; an older one keeps the half-hour rounding', function () {
        ($this->history)('2024-03-20', '2026-12-31');
        $new = ($this->balance)(($this->contract)(AL27_ANNUAL, '2027-01-01', '2027-12-31'));
        $old = ($this->balance)(($this->contract)(AL27_ANNUAL, '2026-06-01', '2026-12-31'));

        expect(LeaveFormat::forBalance($new, 140.0, 8.0))->toBe(trans_choice('hr_leave.units.days_half', 17, ['count' => '17½']))
            ->and(LeaveFormat::forBalance($new, -3.0, 8.0))->toBe(trans_choice('hr_leave.units.days', 0, ['count' => 0]))
            ->and(LeaveFormat::forBalance($old, 140.4, 8.0))->toBe(LeaveFormat::rounded(140.4, 8.0));
    });
});
