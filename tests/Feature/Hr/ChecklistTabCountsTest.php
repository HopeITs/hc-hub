<?php

use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Employee;
use Spatie\Permission\Models\Permission;

/*
| N04 (D12): the "Pending deliveries" and "Pending returns" tabs of the
| Checklists page each show how many items wait for the signed-in person,
| whichever tab is open. The count is the list's own query, counted in SQL.
*/

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->item = ChecklistItem::query()->updateOrCreate(['name' => 'Laptop'], ['order' => 1]);
    $this->holder = Employee::factory()->create(['city_id' => $this->city->id]);

    $this->userWith = function (string ...$permissions): User {
        $user = userWithRole('Team Member', Employee::factory()->create(['city_id' => $this->city->id])->id);

        foreach (['checklists.view-own', ...$permissions] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    };

    $this->toDeliver = fn (User $deliverer, ?int $holderId = null): Checklist => Checklist::query()->create([
        'item_id' => $this->item->id,
        'employee_id' => $holderId ?? $this->holder->id,
        'delivered_id' => $deliverer->employee_id,
        'delivered_status' => 'pending',
    ]);

    $this->toReturn = fn (User $receiver): Checklist => Checklist::query()->create([
        'item_id' => $this->item->id,
        'employee_id' => $this->holder->id,
        'delivered_id' => $this->holder->id,
        'delivered_status' => 'delivered',
        'receiver_id' => $receiver->employee_id,
        'returned_status' => 'pending',
    ]);
});

/**
 * The number on a tab's count chip, or null when the tab shows none.
 */
function checklistTabCount(string $html, string $list): ?int
{
    return preg_match('/data-test="checklist-tab-count-'.$list.'"[^>]*>\s*(\d+)\s*</', $html, $match) === 1 ? (int) $match[1] : null;
}

test('a deliverer on "My items" sees how many hand-overs wait for them, and only theirs', function () {
    $deliverer = ($this->userWith)('checklists.deliver');
    ($this->toDeliver)($deliverer);
    ($this->toDeliver)($deliverer);

    $someoneElse = ($this->userWith)('checklists.deliver');
    ($this->toDeliver)($someoneElse);

    $html = $this->actingAs($deliverer)->get(route('hr.checklists.index'))->assertOk()->getContent();

    expect(checklistTabCount($html, 'delivers'))->toBe(2);
});

test('both tabs show their counts on any tab, and the open list header agrees', function () {
    $user = ($this->userWith)('checklists.deliver', 'checklists.receive');
    ($this->toDeliver)($user);
    ($this->toReturn)($user);
    ($this->toReturn)($user);
    ($this->toReturn)($user);

    $onReturns = $this->actingAs($user)->get(route('hr.checklists.pending-returns'))->assertOk()->getContent();

    expect(checklistTabCount($onReturns, 'delivers'))->toBe(1)
        ->and(checklistTabCount($onReturns, 'returns'))->toBe(3)
        ->and($onReturns)->toMatch('/data-count-badge>\s*3\s*</');
});

test('a zero shows no count, and a user who may not take items back gets no "to return" tab', function () {
    $deliverer = ($this->userWith)('checklists.deliver');
    $html = $this->actingAs($deliverer)->get(route('hr.checklists.index'))->assertOk()->getContent();

    expect(checklistTabCount($html, 'delivers'))->toBeNull()
        ->and($html)->toContain(route('hr.checklists.pending-delivers'))
        ->and($html)->not->toContain(route('hr.checklists.pending-returns'))
        ->and($html)->not->toContain('checklist-tab-count-returns');
});

test('delivering one item drops the tab count by one', function () {
    $deliverer = ($this->userWith)('checklists.deliver');
    $first = ($this->toDeliver)($deliverer);
    ($this->toDeliver)($deliverer);

    $page = Livewire::actingAs($deliverer)->test('hr::checklists.index');
    expect(checklistTabCount($page->html(), 'delivers'))->toBe(2);

    $page->call('markDelivered', $first->id);

    expect(checklistTabCount($page->html(), 'delivers'))->toBe(1);
});

test('the counts cost one query per tab, however many items wait', function () {
    $user = ($this->userWith)('checklists.deliver', 'checklists.receive');
    ($this->toDeliver)($user);
    ($this->toReturn)($user);

    $queriesOnMine = function () use ($user): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get(route('hr.checklists.index'))->assertOk();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $log;
    };

    $queriesOnMine(); // warm-up: the first request also loads permissions and settings once
    $few = $queriesOnMine();

    foreach (range(1, 4) as $ignored) {
        ($this->toDeliver)($user);
        ($this->toReturn)($user);
    }

    $many = $queriesOnMine();
    $countQueries = array_filter($many, fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, '`checklists`'));

    expect(count($many))->toBe(count($few))
        ->and($countQueries)->toHaveCount(2);
});
