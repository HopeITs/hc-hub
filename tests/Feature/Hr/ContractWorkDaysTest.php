<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Contracts\ContractAutoRenewalService;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\AttendanceMonth;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Contracts\ContractAmendmentDescriber;
use Modules\Hr\Support\Contracts\ContractWorkPatterns;
use Modules\Hr\Support\Leave\LeaveBalanceService;
use Modules\Hr\Support\Leave\LeaveRequestPricing;
use Spatie\Permission\Models\Permission;

/*
| "Change days off" on a contract (ContractWorkPatterns::change): the day off
| moved from a date on, without an amendment. "Today" is Tuesday 10 Nov 2026;
| 15 Nov is a Sunday.
*/

beforeEach(function () {
    $this->travelTo('2026-11-10 10:00:00');

    $this->city = City::factory()->create();
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->user = function (string $role, array $permissions = [], ?Employee $employee = null): User {
        $user = User::factory()->role($role)->create(['employee_id' => $employee?->id]);
        $user->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));

        return $user;
    };

    $this->hr = fn (array $extra = []): User => ($this->user)('HR-'.strtoupper($this->city->slug), ['contracts.view', 'contracts.update', ...$extra]);

    /** Sunday to Thursday picked one by one, at a center closed on Friday. */
    $this->contract = function (array $overrides = []): Contract {
        $center = Center::factory()->create(['city_id' => $this->city->id, 'weekends' => '5']);
        $position = Position::factory()->create(['city_id' => $this->city->id, 'center_id' => $center->id, 'max_emp' => 5, 'exist_emp' => 0]);
        $contract = Contract::factory()
            ->for(Employee::factory()->create(['city_id' => $this->city->id]))
            ->for($position)
            ->create(array_merge([
                'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true,
                'weekly_hours' => 40, 'schedule_mode' => ScheduleMode::Fixed->value,
                'work_weekdays' => '0,1,2,3,4', 'work_hours_from' => '09:00', 'work_hours_to' => '17:00',
            ], $overrides));
        app(ContractWorkPatterns::class)->syncInitial($contract);

        return $contract->fresh();
    };

    /** A manager (active role) holding a position today. */
    $this->manager = function (): array {
        $employee = Employee::factory()->create(['city_id' => $this->city->id]);
        $contract = Contract::factory()->for($employee)->create([
            'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true,
        ]);

        return [($this->user)('manager', [], $employee), $contract->position];
    };
});

test('city HR moves the day off from a date and the days before stay', function () {
    $contract = ($this->contract)();

    Livewire::actingAs(($this->hr)())
        ->test('hr::contracts.work-days', ['contractId' => $contract->id])
        ->assertSee(__('hr_contracts.work_days.change'))
        ->call('openChange')
        ->assertSet('days', [0, 1, 2, 3, 4])
        ->call('toggleDay', 4)
        ->call('toggleDay', 6)
        ->set('effectiveFrom', '2026-11-15')
        ->set('note', 'Moved to Thursday')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showChange', false);

    $contract = $contract->fresh();
    expect($contract->workWeekdaysOn('2026-11-14'))->toBe([0, 1, 2, 3, 4])
        ->and($contract->workWeekdaysOn('2026-11-15'))->toBe([0, 1, 2, 3, 6])
        ->and($contract->workWeekdays())->toBe([0, 1, 2, 3, 4]);
});

test('only HR of the contracts city or HR Syria may change the days', function () {
    $contract = ($this->contract)();
    $other = City::factory()->create();

    expect(($this->hr)()->can('changeWorkDays', $contract))->toBeTrue()
        ->and(($this->user)('HR-SYR', ['contracts.view', 'contracts.update'])->can('changeWorkDays', $contract))->toBeTrue()
        ->and(($this->user)('HR-'.strtoupper($other->slug), ['contracts.view', 'contracts.update'])->can('changeWorkDays', $contract))->toBeFalse()
        ->and(($this->user)('HR-'.strtoupper($this->city->slug), ['contracts.view'])->can('changeWorkDays', $contract))->toBeFalse();

    Livewire::actingAs(($this->user)('HR-'.strtoupper($other->slug), ['contracts.view', 'contracts.update']))
        ->test('hr::contracts.work-days', ['contractId' => $contract->id])
        ->assertForbidden();
});

test('a different number of days is an amendment, not a change', function () {
    $contract = ($this->contract)();

    Livewire::actingAs(($this->hr)(['contracts.amend']))
        ->test('hr::contracts.work-days', ['contractId' => $contract->id])
        ->call('openChange')
        ->call('toggleDay', 4)
        ->assertSeeHtml('data-test="work-days-count-differs"')
        ->assertSee(__('hr_contracts.work_days.make_amendment'))
        ->assertSeeHtml('href="'.route('hr.contracts.amend', $contract->id).'"')
        ->set('effectiveFrom', '2026-11-15')
        ->call('save')
        ->assertHasErrors(['days']);

    expect(DB::table('contract_work_patterns')->count())->toBe(1);
});

test('the centers day off cannot be picked or saved', function () {
    $contract = ($this->contract)();

    Livewire::actingAs(($this->hr)())
        ->test('hr::contracts.work-days', ['contractId' => $contract->id])
        ->call('openChange')
        ->call('toggleDay', 5)
        ->assertSet('days', [0, 1, 2, 3, 4]);

    app(ContractWorkPatterns::class)->change($contract, [0, 1, 2, 3, 5], '2026-11-15');
})->throws(ValidationException::class);

test('a date in a locked attendance month is refused', function () {
    $contract = ($this->contract)();
    (new AttendanceMonth)->forceFill(['employee_id' => $contract->employee_id, 'month' => '2026-11-01', 'locked_at' => now()])->save();

    Livewire::actingAs(($this->hr)())
        ->test('hr::contracts.work-days', ['contractId' => $contract->id])
        ->call('openChange')
        ->call('toggleDay', 4)
        ->call('toggleDay', 6)
        ->set('effectiveFrom', '2026-11-02')
        ->call('save')
        ->assertHasErrors(['effectiveFrom']);
});

test('a change on the date an amendment set the days is refused', function () {
    $contract = ($this->contract)();
    $amendmentId = DB::table('contract_amendments')->insertGetId([
        'contract_id' => $contract->id, 'number' => 1, 'status' => 2, 'effective_from' => '2026-11-15',
        'terms_before' => '{}', 'terms_after' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('contract_work_patterns')->insert([
        'contract_id' => $contract->id, 'weekdays' => '0,1,2,3,6', 'effective_from' => '2026-11-15',
        'contract_amendment_id' => $amendmentId, 'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        app(ContractWorkPatterns::class)->change($contract->fresh(), [0, 1, 2, 3, 4], '2026-11-15');
        $this->fail('A change on the date of an amendment was accepted.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('effective_from');
    }

    expect(DB::table('contract_work_patterns')->whereDate('effective_from', '2026-11-15')->value('contract_amendment_id'))->toBe($amendmentId);
});

test('a range contract switches to its own days from the chosen date', function () {
    // Sunday to Thursday as a range, the center closed on Friday.
    $contract = ($this->contract)(['work_weekdays' => null, 'work_day_from' => 0, 'work_day_to' => 4]);
    $pricing = app(LeaveRequestPricing::class);

    app(ContractWorkPatterns::class)->change($contract, [6, 0, 1, 2, 3], '2026-11-15');
    $contract = $contract->fresh();

    expect($pricing->weekendFor($contract, CarbonImmutable::parse('2026-11-12')))->toBe([[5, 6], 'contract'])
        ->and($pricing->weekendFor($contract, CarbonImmutable::parse('2026-11-16')))->toBe([[4, 5], 'contract']);
});

test('an automatic renewal starts with the days worked at the end', function () {
    $this->mock(LeaveBalanceService::class)->shouldIgnoreMissing();
    $contract = ($this->contract)(['end_date' => '2026-11-30', 'auto_renew' => true]);
    app(ContractWorkPatterns::class)->change($contract, [6, 0, 1, 2, 3], '2026-11-15');
    $contract->update(['is_active' => false]);

    $renewal = app(ContractAutoRenewalService::class)->renewIfNeeded($contract->id, CarbonImmutable::parse('2027-01-02'));

    expect($renewal)->not->toBeNull()
        ->and($renewal->workWeekdays())->toBe([0, 1, 2, 3, 6])
        ->and($renewal->fresh()->workWeekdaysOn($renewal->start_date))->toBe([0, 1, 2, 3, 6]);
});

test('the direct or technical manager may change the days and no other manager', function () {
    $contract = ($this->contract)();
    [$direct, $directPosition] = ($this->manager)();
    [$technical, $technicalPosition] = ($this->manager)();
    [$other] = ($this->manager)();
    $contract->position->update(['direct_manager_id' => $directPosition->id, 'tech_manager_id' => $technicalPosition->id]);
    $contract = $contract->fresh();

    expect($direct->can('changeWorkDays', $contract))->toBeTrue()
        ->and($technical->can('changeWorkDays', $contract))->toBeTrue()
        ->and($other->can('changeWorkDays', $contract))->toBeFalse()
        ->and($other->can('viewWorkDays', $contract))->toBeFalse();

    Livewire::actingAs($direct)
        ->test('hr::contracts.work-days', ['contractId' => $contract->id, 'variant' => 'profile'])
        ->call('openChange')
        ->call('toggleDay', 4)
        ->assertSee(__('hr_contracts.work_days.amend_ask_hr'))
        ->assertDontSee(__('hr_contracts.work_days.make_amendment'))
        ->call('toggleDay', 6)
        ->set('effectiveFrom', '2026-11-15')
        ->call('save')
        ->assertHasNoErrors();

    expect($contract->fresh()->workWeekdaysOn('2026-11-15'))->toBe([0, 1, 2, 3, 6]);
});

test('the employee sees their own days and hours but cannot change them', function () {
    $contract = ($this->contract)();
    $self = ($this->user)('employee', [], $contract->employee);

    expect($self->can('viewWorkDays', $contract))->toBeTrue()
        ->and($self->can('changeWorkDays', $contract))->toBeFalse();

    Livewire::actingAs($self)
        ->test('hr::contracts.work-days', ['contractId' => $contract->id, 'variant' => 'profile'])
        ->assertSee(trans_choice('hr_contracts.work_days.weekly_hours', 40, ['count' => 40]))
        ->assertDontSee(__('hr_contracts.work_days.change'))
        ->call('openChange')
        ->assertForbidden();
});

test('an amendment names the picked days, not how many', function () {
    $describer = app(ContractAmendmentDescriber::class);
    $text = (fn (): string => $this->days(['schedule_mode' => ScheduleMode::Fixed->value, 'work_weekdays' => '4,0,6']))->call($describer);

    expect($text)->toBe('Saturday, Sunday, Thursday');
});
