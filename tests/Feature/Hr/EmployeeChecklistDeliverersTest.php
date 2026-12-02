<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Checklists\SaveEmployeeChecklist;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Checklists\ChecklistPeople;
use Modules\Hr\Support\Checklists\EmployeeChecklistRows;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| The employee's checklist after a hire: the hire already asked IT for the
| electronics, and the card and "other" items are still asked here. Each item
| starts with the city's default deliverer when the list names exactly one;
| with several HR picks one, from the city's delivering departments. A ticked
| item is never assigned silently to whoever saved the list.
*/

beforeEach(function () {
    HrAccess::flush();
    Notification::fake();

    ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);

    $this->city = City::factory()->create(['code' => '001']);
    $this->program = Program::factory()->unassigned()->create(['code' => '010']);

    $this->hr = User::factory()->role('HR-'.strtoupper($this->city->slug))->create();
    $this->hr->givePermissionTo(Permission::findOrCreate('employees.update', 'web'));
    $this->hr = $this->hr->fresh();

    $this->staff = function (string $code, ?City $city = null): Employee {
        $city ??= $this->city;
        $department = Department::query()->where('code', $code)->first() ?? Department::factory()->create(['code' => $code]);
        $position = Position::factory()->create(['city_id' => $city->id, 'program_id' => $this->program->id, 'department_id' => $department->id]);
        $employee = Employee::factory()->create(['city_id' => $city->id, 'is_active' => true]);
        Contract::factory()->create(['employee_id' => $employee->id, 'position_id' => $position->id, 'contract_type_id' => 1, 'start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addYear()->toDateString(), 'is_active' => true]);

        return $employee;
    };

    $this->item = fn (string $name, int $order, string $group): ChecklistItem => ChecklistItem::query()->updateOrCreate(['name' => $name], ['order' => $order, 'onboarding_group' => $group]);
    $this->default = fn (ChecklistItem $item, Employee $deliverer) => DefaultDeliverable::query()->create(['employee_id' => $deliverer->id, 'city_id' => $this->city->id, 'item_id' => $item->id]);

    $this->newcomer = Employee::factory()->create(['city_id' => $this->city->id]);
    $this->row = fn (ChecklistItem $item): ?array => collect(EmployeeChecklistRows::for($this->newcomer->fresh()))->firstWhere('item_id', $item->id);
});

test('a newcomer sees the card and other items, each starting with the one default deliverer even after the hire asked IT', function () {
    $email = ($this->item)('Email', 1, ChecklistItem::GROUP_ELECTRONICS);
    $card = ($this->item)('ID Cartoon', 2, ChecklistItem::GROUP_CARD);
    $photo = ($this->item)('Web photo', 2, ChecklistItem::GROUP_OTHER);
    $it = ($this->staff)('IT');
    $comm = ($this->staff)('CT');
    ($this->default)($card, $comm);
    Checklist::query()->create(['item_id' => $email->id, 'employee_id' => $this->newcomer->id, 'delivered_id' => $it->id, 'delivered_status' => 'pending']);

    expect(($this->row)($card)['delivered_id'])->toBe($comm->id)
        ->and(($this->row)($email)['delivered_id'])->toBe($it->id)
        ->and(($this->row)($photo))->not->toBeNull();
});

test('with two default deliverers named for an item, none is guessed', function () {
    $card = ($this->item)('ID Cartoon', 2, ChecklistItem::GROUP_CARD);
    ($this->default)($card, ($this->staff)('CT'));
    ($this->default)($card, ($this->staff)('CT'));

    expect(($this->row)($card)['delivered_id'])->toBeNull();
});

test('a ticked item with nobody to hand it over is refused, not given to whoever saved', function () {
    $card = ($this->item)('ID Cartoon', 2, ChecklistItem::GROUP_CARD);
    $this->hr->forceFill(['employee_id' => ($this->staff)('HR')->id])->save();
    $this->actingAs($this->hr->fresh());

    expect(fn () => app(SaveEmployeeChecklist::class)->handle($this->newcomer, [['item_id' => $card->id, 'is_selected' => true, 'delivered_id' => null, 'receiver_id' => null]]))
        ->toThrow(ValidationException::class);

    expect(Checklist::query()->where('employee_id', $this->newcomer->id)->exists())->toBeFalse();
});

test('the deliverer list is the city’s delivering staff and the person filling it, not another city’s', function () {
    $comm = ($this->staff)('CT');
    $finance = ($this->staff)('Fin');
    $elsewhere = ($this->staff)('IT', City::factory()->create(['code' => '002']));
    $me = Employee::factory()->create(['city_id' => $this->city->id]);

    $ids = ChecklistPeople::deliverers($this->newcomer, $me->id)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

    expect($ids)->toContain($comm->id, $me->id)
        ->not->toContain($finance->id)
        ->not->toContain($elsewhere->id);
});

test('the migration renames the Communication department code from Comm to CT and back', function () {
    Department::query()->where('code', 'CT')->delete();
    $department = Department::factory()->create(['code' => 'Comm']);
    $migration = require base_path('modules/Hr/database/migrations/2026_12_02_000102_rename_communication_department_code.php');

    $migration->up();
    expect(DB::table('departments')->where('id', $department->id)->value('code'))->toBe('CT');

    $migration->down();
    expect(DB::table('departments')->where('id', $department->id)->value('code'))->toBe('Comm');
});
