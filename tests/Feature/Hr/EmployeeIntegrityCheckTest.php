<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Employees\ToggleEmployeeStatus;
use Modules\Hr\Console\CheckEmployeeIntegrityCommand;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Journeys\Notifications\JourneyNotice;
use Spatie\Permission\Models\Permission;

/*
| People, contracts and positions that disagree are listed nightly for HR, and
| someone with a running contract cannot be deactivated by hand (HR decision
| 2026-11-26): the contract is ended first, so its seat is freed.
*/

beforeEach(function () {
    $this->travelTo('2026-11-26 22:00:00');
    $this->running = fn (Employee $employee, array $attributes = []): Contract => Contract::factory()->for($employee)->create([
        'type' => ContractTypeEnum::FullTime->value,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'is_active' => true,
        ...$attributes,
    ]);
});

test('each kind of disagreement is listed', function () {
    $staleEnd = ($this->running)(Employee::factory()->create(), ['end_date' => '2026-11-25']);
    $staleTermination = ($this->running)(Employee::factory()->create(), ['terminated_at' => '2026-11-25']);
    $terminatedToday = ($this->running)(Employee::factory()->create(), ['terminated_at' => '2026-11-26']);
    $leaver = ($this->running)(Employee::factory()->create(['is_active' => false]));
    $never = Employee::factory()->create(['is_active' => true]);
    $ended = Employee::factory()->create(['is_active' => true]);
    ($this->running)($ended, ['start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'is_active' => false]);
    $starting = Employee::factory()->create(['is_active' => true]);
    ($this->running)($starting, ['start_date' => '2026-12-01', 'is_active' => false]);
    $orphan = Position::factory()->create(['is_active' => true, 'direct_manager_id' => null, 'title_en' => 'Field officer']);
    $ceo = Position::factory()->create(['is_active' => true, 'direct_manager_id' => null, 'title_en' => 'Chief Executive Officer']);

    $findings = app(CheckEmployeeIntegrityCommand::class)->findings();

    expect($findings['ended'])->toContain($staleEnd->id, $staleTermination->id)->not->toContain($terminatedToday->id)
        ->and($findings['inactive'])->toContain($leaver->id)
        ->and($findings['never_contracted'])->toContain($never->id)->not->toContain($starting->id)
        ->and($findings['last_contract_ended'])->toContain($ended->id)->not->toContain($starting->id)
        ->and($findings['no_manager'])->toContain($orphan->id)->not->toContain($ceo->id);
});

test('the nightly check fails and tells HR Syria once per distinct list', function () {
    Notification::fake();
    Cache::forget(CheckEmployeeIntegrityCommand::NOTICE_CACHE_KEY);
    $hr = User::factory()->role('HR-SYR')->create();
    ($this->running)(Employee::factory()->create(['is_active' => false]));

    $this->artisan(CheckEmployeeIntegrityCommand::class, ['--check' => true])->assertFailed();
    $this->artisan(CheckEmployeeIntegrityCommand::class, ['--check' => true])->assertFailed();

    Notification::assertSentToTimes($hr, JourneyNotice::class, 1);
    Notification::assertSentTo($hr, JourneyNotice::class, fn (JourneyNotice $notice): bool => $notice->kind === 'records-disagree' && $notice->params['inactive'] >= 1);

    ($this->running)(Employee::factory()->create(['is_active' => false]));
    $this->artisan(CheckEmployeeIntegrityCommand::class, ['--check' => true])->assertFailed();

    Notification::assertSentToTimes($hr, JourneyNotice::class, 2);
});

test('someone with a running contract cannot be deactivated until it is ended', function () {
    $this->actingAs(User::factory()->create()->givePermissionTo(Permission::findOrCreate('employees.view'), Permission::findOrCreate('employees.update'))->refresh());
    $employee = Employee::factory()->create(['is_active' => true]);
    $contract = ($this->running)($employee);

    expect(fn () => app(ToggleEmployeeStatus::class)->handle($employee->fresh()))->toThrow(ValidationException::class)
        ->and($employee->fresh()->is_active)->toBeTrue();

    $contract->forceFill(['terminated_at' => '2026-11-30'])->save();

    expect(fn () => app(ToggleEmployeeStatus::class)->handle($employee->fresh()))->toThrow(ValidationException::class);

    $contract->forceFill(['is_active' => false, 'end_date' => '2026-11-26', 'terminated_at' => '2026-11-26'])->save();
    $this->travelTo('2026-11-27 09:00:00');

    expect(app(ToggleEmployeeStatus::class)->handle($employee->fresh())->is_active)->toBeFalse();
});

test('the employee list shows the refusal instead of deactivating', function () {
    $hr = User::factory()->create()->givePermissionTo(Permission::findOrCreate('employees.view'), Permission::findOrCreate('employees.update'))->refresh();
    $employee = Employee::factory()->create(['is_active' => true]);
    ($this->running)($employee);

    Livewire::actingAs($hr)->test('hr::employees.index')
        ->call('confirm', 'toggle', $employee->id)
        ->call('runConfirmed')
        ->assertDispatched('toast-show');

    expect($employee->fresh()->is_active)->toBeTrue();
});
