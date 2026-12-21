<?php

use App\Models\Role;
use App\Support\Desk\Panels;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Permission;

dataset('desk roles', ['General Manager', 'Public Relations Manager', 'Public Relations', 'MEAL', 'Financial', 'Managers', 'Media Team', 'Media Manager', 'Team Member', 'HR-SYR', 'HR-ALP', 'HR-HMS', 'HR-DMS', 'HR-LAT', 'HR-TAR', 'general-manager', 'manager', 'employee']);

/**
 * @return list<string>
 */
function deskPanelIds(User $user): array
{
    return array_column(app(Panels::class)->layoutFor($user), 'panel');
}

test('each role starts from its own layout, and a Super Admin from the General Manager one', function () {
    expect(deskPanelIds(User::factory()->role('Team Member')->create()))->toBe(['hr-glance', 'needs', 'overdue', 'hr-attention', 'hr-news', 'hr-next-holiday', 'tasks', 'coming'])
        ->and(deskPanelIds(User::factory()->role('Super Admin')->create()))->toContain('glance', 'money', 'pipeline')
        /* hc-hr's order of role families: an administrator who is also a Team Member still starts from the leadership layout. */
        ->and(deskPanelIds(User::factory()->role('Super Admin')->create()->assignRole('Team Member')))->toContain('glance', 'money', 'pipeline')
        /* A department manager, so the deliverables panel is still offered (W-14, D-65). */
        ->and(deskPanelIds(User::factory()->role('Financial')->create(['employee_id' => insertHrDepartmentManager()])))->toBe(['hr-glance', 'needs', 'overdue', 'hr-attention', 'hr-news', 'hr-next-holiday', 'money', 'transfers', 'deliverables', 'duties']);
});

test('a role without a layout falls back to the Team Member one, minus what it may not see', function () {
    expect(deskPanelIds(User::factory()->withoutEmployee()->create()))->toBe(['hr-glance', 'needs', 'overdue', 'hr-news']);
});

test('a saved layout drops forbidden, unknown and repeated panels and fixes a bad size', function () {
    $user = User::factory()->role('Team Member')->create(['desk_layout' => [
        ['panel' => 'money', 'size' => 'L'],
        ['panel' => 'nonsense', 'size' => 'L'],
        ['panel' => 'tasks', 'size' => 'HUGE'],
        ['panel' => 'tasks', 'size' => 'S'],
        'not an entry',
        ['panel' => 'needs', 'size' => 'XL'],
    ]]);

    expect(app(Panels::class)->layoutFor($user))->toBe([
        ['panel' => 'tasks', 'size' => 'XL', 'cols' => 12, 'rows' => 4],
        ['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4],
    ]);
});

test('a saved layout with holes opens flush: every row fills twelve columns at its tallest card\'s height', function () {
    $user = User::factory()->role('Team Member')->create(['desk_layout' => [
        ['panel' => 'tasks', 'size' => 'W', 'cols' => 7, 'rows' => 4],
        ['panel' => 'needs', 'size' => 'W', 'cols' => 7, 'rows' => 5],
        ['panel' => 'todo', 'size' => 'S', 'cols' => 3, 'rows' => 2],
        ['panel' => 'coming', 'size' => 'M', 'cols' => 4, 'rows' => 6],
    ]]);

    expect(array_map(fn (array $entry): array => [$entry['panel'], $entry['cols'], $entry['rows']], app(Panels::class)->layoutFor($user)))->toBe([
        ['tasks', 12, 4],
        ['needs', 8, 5],
        ['todo', 4, 5],
        ['coming', 12, 6],
    ]);
});

test('a short row shares the spare columns in proportion, never under the minimum, and a full row is left alone', function () {
    $panels = app(Panels::class);

    expect($panels->fitRow([4, 4]))->toBe([6, 6])
        ->and($panels->fitRow([3, 3, 3]))->toBe([4, 4, 4])
        ->and($panels->fitRow([7, 5]))->toBe([7, 5])
        ->and($panels->fitRow([12, 3]))->toBe([9, 3]);
});

test('every role opens on full rows, with no empty columns', function (string $role) {
    $row = 0;

    foreach (app(Panels::class)->layoutFor(User::factory()->role($role)->create()) as $entry) {
        $row += $entry['cols'];
        expect($row)->toBeLessThanOrEqual(12);
        $row %= 12;
    }

    expect($row)->toBe(0);
})->with('desk roles');

test('a card saved narrower than the minimum opens at the minimum', function () {
    $user = User::factory()->role('Team Member')->create(['desk_layout' => [
        ['panel' => 'tasks', 'size' => 'S', 'cols' => 1, 'rows' => 4],
        ['panel' => 'needs', 'size' => 'W', 'cols' => 9, 'rows' => 4],
    ]]);

    expect(app(Panels::class)->layoutFor($user)[0]['cols'])->toBe(Panels::MinCols);
});

test('Add never lists the panels a role may not see', function () {
    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::desk.index')
        ->assertDontSeeHtml("add('money')")
        ->assertDontSeeHtml('data-locked-panel')
        ->assertDontSee(__('desk.panel.money.locked'));
});

test('Add offers the To-do panel with the work panels', function () {
    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::desk.index')
        ->assertSeeHtml("add('todo')")
        ->assertSeeHtml("add('tasks')");
});

test('the desk has no My day clock or density switch', function () {
    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::desk.index')
        ->assertDontSeeHtml('data-desk-day')
        ->assertDontSeeHtml('data-desk-density');
});

test('the desk has no quick-action strip', function () {
    Livewire::actingAs(User::factory()->role('Super Admin')->create())
        ->test('pages::desk.index')
        ->assertDontSeeHtml('data-desk-start')
        ->assertDontSeeHtml('data-desk-start-action');
});

test('a card is sized only from its own edges, with no size controls in its menu or the customize sheet', function () {
    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('desk.panels.tasks', ['size' => 'L', 'gridCols' => 5, 'gridRows' => 3])
        ->assertSeeHtml('data-resize="start"')
        ->assertDontSeeHtml('deskGridPicker')
        ->assertDontSeeHtml('menuitemradio');

    Livewire::actingAs(User::factory()->role('Team Member')->create())
        ->test('pages::desk.index')
        ->assertDontSeeHtml('for="cz-tasks"');
});

test('the annual plans panel is gone, even from a layout saved before', function () {
    $user = User::factory()->role('Super Admin')->create(['desk_layout' => [['panel' => 'plans', 'size' => 'L'], ['panel' => 'needs', 'size' => 'L']]]);

    expect(app(Panels::class)->availableTo($user))->not->toHaveKey('plans')
        ->and(deskPanelIds($user))->toBe(['needs']);
});

/**
 * A staff member who may see every HR card: the permissions behind them come
 * from the HR app's own roles, which the test database does not seed.
 */
function deskHrStaff(string ...$roles): User
{
    $user = User::factory()->create(['employee_id' => insertHrDepartmentManager()]);
    $user->assignRole(array_map(fn (string $role): Role => Role::findOrCreate($role, 'web'), $roles));
    $user->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), ['leaves.view-own', 'leaves.decide', 'contracts.view', 'statistics.view', 'checklists.view-own', 'checklists.deliver']));

    return $user;
}

test('each role starts with every HR card its layout names, and each of them draws', function (string $role) {
    $user = deskHrStaff($role);
    $panels = app(Panels::class);
    $hrCards = fn (array $layout): array => array_values(array_filter(array_column($layout, 'panel'), fn (string $id): bool => str_starts_with($id, 'hr-')));

    // As in hc-hr, a card the person may not have is left out: the board meeting is for board members only.
    $drawn = array_values(array_diff($hrCards($panels->defaultLayoutFor($user)), ['hr-board-meeting']));

    expect($drawn)->not->toBeEmpty()
        ->and($hrCards($panels->layoutFor($user)))->toBe($drawn);

    foreach ($hrCards($panels->layoutFor($user)) as $card) {
        Livewire::actingAs($user)->test('hr::desk.card', ['card' => $card])->assertOk();
    }
})->with('desk roles');

test('someone holding a Tracking role and an HR role starts from one Desk with both apps on it, hc-hr\'s cards first', function () {
    expect(deskPanelIds(deskHrStaff('Team Member', 'employee')))->toBe(['hr-glance', 'hr-late', 'hr-decisions', 'needs', 'overdue', 'hr-attention', 'hr-my-leaves', 'hr-news', 'hr-next-holiday', 'tasks', 'coming'])
        ->and(deskPanelIds(deskHrStaff('Managers', 'manager')))->toContain('myteam', 'hr-who-is-out', 'hr-team', 'hr-attention');
});

/*
| Project removal, 2026-12-09: the Every project and Project flow cards are
| gone. A desk saved while they were on it must still open.
*/

test('a desk saved with the removed project cards opens without them, with no hole, and forgets their pins', function () {
    $user = User::factory()->role('Team Member')->create([
        'desk_layout' => [
            ['panel' => 'needs', 'size' => 'M', 'cols' => 4, 'rows' => 4],
            ['panel' => 'projects', 'size' => 'M', 'cols' => 4, 'rows' => 4],
            ['panel' => 'flow', 'size' => 'M', 'cols' => 4, 'rows' => 4],
            ['panel' => 'tasks', 'size' => 'L', 'cols' => 6, 'rows' => 5],
            ['panel' => 'coming', 'size' => 'L', 'cols' => 6, 'rows' => 5],
        ],
        'desk_panel_flags' => ['pinned' => ['projects', 'tasks'], 'folded' => ['flow']],
    ]);

    expect(app(Panels::class)->availableTo($user))->not->toHaveKeys(['projects', 'flow'])
        ->and(array_map(fn (array $entry): array => [$entry['panel'], $entry['cols'], $entry['rows']], app(Panels::class)->layoutFor($user)))->toBe([
            ['needs', 5, 5],
            ['tasks', 7, 5],
            ['coming', 12, 5],
        ]);

    // The hub's desk renders its cards lazily, so the page is read for what must be absent.
    Livewire::actingAs($user)->test('pages::desk.index')
        ->assertOk()
        ->assertDontSeeHtml('id="dk-panel-projects"')
        ->assertDontSeeHtml('id="dk-panel-flow"');
});
