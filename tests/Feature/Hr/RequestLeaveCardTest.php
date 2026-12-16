<?php

use App\Support\Desk\Panels;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveTypeCases;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Support\Desk\HrPanels;
use Spatie\Permission\Models\Permission;

/*
| N06 (D16): the "Request leave" Desk card asks only the leave type and the
| dates, then opens the one leave form on My leaves with both filled in
| (?new=1&balance=&date=&to=). The card sends nothing; the page re-checks
| every value and ignores what it may not take.
| "Today" is Wednesday 2026-10-21.
*/

beforeEach(function () {
    $this->travelTo('2026-10-21 10:00:00');

    LeaveType::query()->find(LeaveTypeCases::Annual) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::Annual]);
    LeaveType::query()->find(LeaveTypeCases::FullSick) ?? LeaveType::factory()->create(['id' => LeaveTypeCases::FullSick, 'base_days' => 5]);
    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->employeeWithBalances = function (array $balances): User {
        $employee = Employee::factory()->create();
        $contract = Contract::factory()->for($employee)->create([
            'contract_type_id' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'weekly_hours' => 40, 'is_active' => true,
        ]);

        foreach ($balances as $attributes) {
            LeaveBalance::factory()->for($contract)->create($attributes);
        }

        return User::factory()->create(['employee_id' => $employee->id]);
    };

    $this->grant = function (User $user, array $permissions): User {
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    };

    $this->user = ($this->grant)(($this->employeeWithBalances)([
        ['type_id' => LeaveTypeCases::Annual, 'deserved' => 160],
        ['type_id' => LeaveTypeCases::FullSick, 'deserved' => 40],
    ]), ['leaves.view-own', 'leaves.create']);

    $this->balances = LeaveBalance::query()
        ->whereHas('contract', fn ($query) => $query->where('employee_id', $this->user->employee_id))
        ->orderBy('type_id')
        ->get();
    $this->annual = $this->balances->firstWhere('type_id', LeaveTypeCases::Annual);
    $this->sick = $this->balances->firstWhere('type_id', LeaveTypeCases::FullSick);
});

test('the card is offered to an employee who may request leave and has a balance', function () {
    expect(app(Panels::class)->availableTo($this->user))->toHaveKey(HrPanels::RequestLeave);
});

test('the card is not offered without leaves.create', function () {
    $viewer = ($this->grant)(($this->employeeWithBalances)([
        ['type_id' => LeaveTypeCases::Annual, 'deserved' => 160],
    ]), ['leaves.view-own']);

    expect(app(Panels::class)->availableTo($viewer))->not->toHaveKey(HrPanels::RequestLeave);
});

test('the card is not offered when no leave type is left to take', function () {
    $spent = ($this->grant)(($this->employeeWithBalances)([
        ['type_id' => LeaveTypeCases::FullSick, 'deserved' => 40, 'used' => 40],
    ]), ['leaves.view-own', 'leaves.create']);

    expect(app(Panels::class)->availableTo($spent))->not->toHaveKey(HrPanels::RequestLeave);
});

test('the card is in no role\'s starting layout', function () {
    $placed = collect(HrPanels::RoleLayouts)->flatten()->all();

    expect($placed)->not->toContain(HrPanels::RequestLeave);
});

test('the card lists each type with the days left the leave form shows', function () {
    $form = Livewire::actingAs($this->user)->test('hr::leave.index')->call('openRequestForm');
    $offered = $form->instance()->requestBalances;

    $card = Livewire::actingAs($this->user)
        ->test('hr::desk.request-leave', ['card' => HrPanels::RequestLeave])
        ->assertOk()
        ->assertSeeHtml('data-panel="'.HrPanels::RequestLeave.'"');

    expect($offered)->toHaveCount(2);

    foreach ($offered as $type) {
        $card->assertSeeHtml('value="'.$type['id'].'"')
            ->assertSee($type['label'])
            ->assertSee($type['remaining']);
    }
});

test('the card\'s link carries the chosen type and dates to the leave form', function () {
    Livewire::actingAs($this->user)
        ->test('hr::desk.request-leave', ['card' => HrPanels::RequestLeave])
        ->assertSeeHtml('href="'.e(route('hr.leave.index', ['new' => 1, 'date' => '2026-10-21', 'to' => '2026-10-21'])).'"')
        ->set('balance', (string) $this->sick->id)
        ->set('from', '2026-11-03')
        ->set('to', '2026-11-05')
        ->assertSeeHtml('href="'.e(route('hr.leave.index', ['new' => 1, 'balance' => $this->sick->id, 'date' => '2026-11-03', 'to' => '2026-11-05'])).'"');
});

test('the card never puts a type it does not offer into its link', function () {
    $other = ($this->employeeWithBalances)([['type_id' => LeaveTypeCases::Annual, 'deserved' => 160]]);
    $foreign = LeaveBalance::query()->whereHas('contract', fn ($query) => $query->where('employee_id', $other->employee_id))->value('id');

    Livewire::actingAs($this->user)
        ->test('hr::desk.request-leave', ['card' => HrPanels::RequestLeave])
        ->set('balance', (string) $foreign)
        ->assertDontSeeHtml('balance='.$foreign);
});

test('the leaves page opens the form with the type and dates filled in', function () {
    $this->actingAs($this->user);

    Livewire::withQueryParams(['new' => '1', 'balance' => (string) $this->sick->id, 'date' => '2026-11-03', 'to' => '2026-11-05'])
        ->test('hr::leave.index')
        ->assertSet('showRequestModal', true)
        ->assertSet('leaveBalanceId', (string) $this->sick->id)
        ->assertSet('startAt', '2026-11-03')
        ->assertSet('endAt', '2026-11-05');
});

test('the leaves page ignores what it may not take', function (Closure $query, string $balance, string $start, string $end) {
    $this->actingAs($this->user);

    Livewire::withQueryParams(['new' => '1'] + $query($this))
        ->test('hr::leave.index')
        ->assertSet('showRequestModal', true)
        ->assertSet('leaveBalanceId', $balance)
        ->assertSet('startAt', $start)
        ->assertSet('endAt', $end);
})->with([
    'another employee\'s balance' => [function ($test): array {
        $other = ($test->employeeWithBalances)([['type_id' => LeaveTypeCases::Annual, 'deserved' => 160]]);

        return ['balance' => (string) LeaveBalance::query()->whereHas('contract', fn ($query) => $query->where('employee_id', $other->employee_id))->value('id')];
    }, '', '2026-10-21', '2026-10-21'],
    'a used-up balance' => [function ($test): array {
        $test->sick->forceFill(['used' => 40])->save();

        return ['balance' => (string) $test->sick->id];
    }, '', '2026-10-21', '2026-10-21'],
    'not a number' => [fn (): array => ['balance' => 'abc'], '', '2026-10-21', '2026-10-21'],
    'a past date' => [fn (): array => ['date' => '2026-10-01', 'to' => '2026-10-02'], '', '2026-10-21', '2026-10-21'],
    'an end before the start' => [fn (): array => ['date' => '2026-11-05', 'to' => '2026-11-03'], '', '2026-11-05', '2026-11-05'],
    'a malformed end' => [fn (): array => ['date' => '2026-11-03', 'to' => '5/11/2026'], '', '2026-11-03', '2026-11-03'],
    'an end alone, from today on' => [fn (): array => ['to' => '2026-10-23'], '', '2026-10-21', '2026-10-23'],
]);
