<?php

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\BadgeType;
use Modules\Hr\Enums\ContractPlace;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Enums\Currency;
use Modules\Hr\Enums\PayMode;
use Modules\Hr\Enums\SalaryPer;
use Modules\Hr\Enums\ScheduleMode;
use Modules\Hr\Models\Badge;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractPayTier;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\SalaryCipher;
use Modules\Hr\Support\Settings\HrAccess as SettingsHrAccess;
use Spatie\Permission\Models\Permission;

/*
| Pay figures are ciphertext at rest (EncryptedSalary under SalaryCipher) and
| are read only by an active HR role (HrAccess::canViewSalary): the contract
| page, the printed contract, the employee profile and the employee CSV never
| show a salary to anyone else, the super admin included.
*/

/** A login with the role and the given permissions. */
function salaryViewer(string $role, string ...$permissions): User
{
    $user = User::factory()->role($role)->create();

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

beforeEach(function () {
    SettingsHrAccess::flush();

    $this->city = City::factory()->create();
    $this->cityRole = 'HR-'.strtoupper($this->city->slug);
    $this->employee = Employee::factory()->create(['city_id' => $this->city->id, 'username' => 'paid.person', 'is_active' => true]);
    $position = Position::factory()->create(['city_id' => $this->city->id, 'center_id' => null, 'max_emp' => 5, 'exist_emp' => 0]);
    $type = ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->contract = Contract::factory()->for($this->employee)->for($position)->create([
        'contract_type_id' => $type->id, 'start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addMonths(6)->toDateString(),
        'weekly_hours' => 40, 'schedule_mode' => ScheduleMode::Fixed->value,
        'type' => ContractTypeEnum::FullTime->value, 'place' => ContractPlace::Onsite->value,
        'work_hours_from' => '08:00', 'work_hours_to' => '16:00', 'is_active' => true,
        'pay_mode' => PayMode::Fixed->value, 'currency' => Currency::USD->value, 'salary' => 987654, 'salary_per' => SalaryPer::Month->value,
    ]);

    $this->figure = '987,654';
});

test('a salary is stored as ciphertext and read back as the figure', function () {
    $raw = DB::table('contracts')->where('id', $this->contract->id)->value('salary');

    expect($raw)->not->toBeNumeric()
        ->not->toContain('987654')
        ->and(app(SalaryCipher::class)->decrypt($raw))->toBe('987654.00')
        ->and($this->contract->fresh()->salary)->toBe('987654.00');
});

test('a pay tier amount is stored as ciphertext too', function () {
    $tier = ContractPayTier::query()->create(['contract_id' => $this->contract->id, 'condition_en' => 'Base', 'condition_ar' => 'أساسي', 'amount' => 4321, 'sort_order' => 1]);

    $raw = DB::table('contract_pay_tiers')->where('id', $tier->id)->value('amount');

    expect($raw)->not->toBeNumeric()
        ->and(app(SalaryCipher::class)->decrypt($raw))->toBe('4321.00');
});

test('the contract page shows the salary to HR of the city', function () {
    Livewire::actingAs(salaryViewer($this->cityRole, 'contracts.view'))
        ->test('hr::contracts.show', ['contract' => $this->contract])
        ->assertSee($this->figure);
});

test('the contract page hides the salary from a viewer who is not HR', function (string $role) {
    Livewire::actingAs(salaryViewer($role, 'contracts.view'))
        ->test('hr::contracts.show', ['contract' => $this->contract])
        ->assertOk()
        ->assertDontSee($this->figure)
        ->assertSet('canViewPay', false);
})->with(['General Manager', 'Super Admin']);

test('the printed contract is served to HR with export rights and carries the pay clause', function () {
    $this->actingAs(salaryViewer($this->cityRole, 'contracts.view', 'contracts.export'))
        ->get(route('hr.contracts.print', $this->contract))
        ->assertOk()
        ->assertSee($this->figure);
});

test('the printed contract is refused to an exporter who may not read pay', function (string $role) {
    $this->actingAs(salaryViewer($role, 'contracts.view', 'contracts.export'))
        ->get(route('hr.contracts.print', $this->contract))
        ->assertForbidden();

    $this->actingAs(salaryViewer($role, 'contracts.view', 'contracts.export'))
        ->get(route('hr.contracts.legal', $this->contract))
        ->assertForbidden();
})->with(['General Manager', 'Super Admin']);

test('the employee profile shows the salary only to HR of the city', function () {
    Livewire::actingAs(salaryViewer($this->cityRole, 'employees.view', 'contracts.view'))
        ->test('hr::employees.show', ['employee' => $this->employee])
        ->set('tab', 'contracts')
        ->assertSet('tab', 'contracts')
        ->assertSee($this->figure);
});

test('the employee profile hides the salary from a viewer who is not HR of the city', function (Closure $role) {
    Livewire::actingAs(salaryViewer($role(), 'employees.view', 'contracts.view'))
        ->test('hr::employees.show', ['employee' => $this->employee])
        ->set('tab', 'contracts')
        ->assertSet('canViewFinancial', false)
        ->assertDontSee($this->figure);
})->with([
    'general manager' => fn () => 'General Manager',
    'super admin' => fn () => 'Super Admin',
    'HR of another city' => fn () => 'HR-'.strtoupper(City::factory()->create()->slug),
]);

test('the employee CSV export never carries a salary', function () {
    $page = Livewire::actingAs(salaryViewer($this->cityRole, 'employees.view', 'employees.export'))
        ->test('hr::employees.index')
        ->call('exportCsv')
        ->assertFileDownloaded();

    $cells = collect(downloadedCsv($page))->flatten();

    expect($cells->contains($this->employee->id))->toBeTrue()
        ->and($cells->contains(fn (?string $cell): bool => str_contains((string) $cell, '987654') || str_contains((string) $cell, $this->figure)))->toBeFalse();
});

test('a salary-increase badge stores both figures as ciphertext', function () {
    $badge = Badge::factory()->for($this->employee)->create([
        'type' => (string) BadgeType::Salary_Increase->value,
        'current_salary' => '400',
        'new_salary' => '450.5',
    ]);

    $raw = DB::table('badges')->where('id', $badge->id)->first(['current_salary', 'new_salary']);

    expect($raw->current_salary)->not->toBeNumeric()
        ->and($raw->new_salary)->not->toBeNumeric()
        ->and(app(SalaryCipher::class)->decrypt($raw->current_salary))->toBe('400.00')
        ->and($badge->fresh()->new_salary)->toBe('450.50');
});

test('the badge migration encrypts plain figures on file and leaves ciphertext alone', function () {
    $plain = Badge::factory()->for($this->employee)->create(['type' => (string) BadgeType::Salary_Increase->value]);
    DB::table('badges')->where('id', $plain->id)->update(['current_salary' => '400.00', 'new_salary' => '450.00']);

    $encrypted = Badge::factory()->for($this->employee)->create(['type' => (string) BadgeType::Salary_Increase->value, 'current_salary' => '700', 'new_salary' => null]);
    $cipherBefore = DB::table('badges')->where('id', $encrypted->id)->value('current_salary');

    $migration = require base_path('modules/Hr/database/migrations/2026_12_01_000001_encrypt_badge_salaries.php');
    $migration->encryptRows();
    $migration->encryptRows();

    $raw = DB::table('badges')->where('id', $plain->id)->first(['current_salary', 'new_salary']);

    expect($raw->current_salary)->not->toBeNumeric()
        ->and(app(SalaryCipher::class)->decrypt($raw->current_salary))->toBe('400.00')
        ->and($plain->fresh()->new_salary)->toBe('450.00')
        ->and(DB::table('badges')->where('id', $encrypted->id)->value('current_salary'))->toBe($cipherBefore)
        ->and($encrypted->fresh()->new_salary)->toBeNull();
});
