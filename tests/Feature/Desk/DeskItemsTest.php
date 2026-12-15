<?php

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorReport;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\Task;

/**
 * What is on the person's home screen: the tiles shown, in order (HomeLayout).
 *
 * @return list<string>
 */
function placedItems(User $user): array
{
    $home = app(HomeLayout::class);
    $home->forgetStored($user);

    return $home->shown($user->fresh());
}

/**
 * Save a home layout showing only these tiles, in order, as the home screen
 * would: every other tile of the role's default is kept, hidden.
 *
 * @param  list<string>  $keys
 */
function homeWith(User $user, array $keys): void
{
    $home = app(HomeLayout::class);
    $shown = array_map(fn (string $key): array => ['key' => $key, 'size' => '6x4', 'pinned' => false, 'hidden' => false], $keys);
    $hidden = array_map(fn (array $item): array => ['hidden' => true, 'pinned' => false] + $item, array_filter($home->defaults($user), fn (array $item): bool => ! in_array($item['key'], $keys, true)));

    $home->store($user, [...$shown, ...array_values($hidden)]);
}

test('every page lands on the desk as its own panel, else its page card, else a button', function () {
    $panels = app(Panels::class);
    $admin = User::factory()->role('Super Admin')->create();

    expect($panels->itemForRoute($admin, 'tasks.index'))->toBe('tasks')
        ->and($panels->itemForRoute($admin, 'proposals.index'))->toBe('pipeline')
        ->and($panels->itemForRoute($admin, 'admin.evidence-types.index'))->toBe('p-admin-evidence-types')
        ->and($panels->itemForRoute($admin, 'funding-agreements.index'))->toBe('p-funding-agreements')
        ->and($panels->itemForRoute($admin, 'security.edit'))->toBe('g-security-edit')
        ->and($panels->itemForRoute($admin, 'dashboard'))->toBeNull();
});

test('page cards and buttons are offered exactly when their page is', function () {
    $panels = app(Panels::class);
    $teamMember = $panels->availableTo(User::factory()->role('Team Member')->create());
    $mediaTeam = $panels->availableTo(User::factory()->role('Media Team')->create());
    $meal = $panels->availableTo(User::factory()->role('MEAL')->create());

    expect($mediaTeam)->not->toHaveKeys(['p-admin-evidence-types', 'a-evidence-type', 'g-admin-evidence-types', 'p-admin-accounts', 'a-transfer'])
        ->and($mediaTeam)->toHaveKeys(['a-task', 'g-security-edit'])
        ->and($teamMember)->not->toHaveKey('a-task')
        ->and($meal)->toHaveKeys(['p-admin-evidence-types', 'a-evidence-type', 'g-admin-evidence-types'])
        ->and($meal['p-admin-evidence-types']['kind'])->toBe('card')
        ->and($meal['a-evidence-type']['kind'])->toBe('action')
        ->and($meal['g-admin-evidence-types']['kind'])->toBe('page');
});

test('a button may be one row unit tall, anything else at least two, and a row takes its tallest minimum', function () {
    $panels = app(Panels::class);

    expect($panels->sized('a-task', 'S', 3, 1)['rows'])->toBe(1)
        ->and($panels->sized('p-programs', 'L', 6, 1)['rows'])->toBe(Panels::MinRows)
        ->and($panels->sized('tasks', 'L', 6, 1)['rows'])->toBe(Panels::MinRows)
        ->and($panels->flush([$panels->sized('a-task', 'S', 6, 1), $panels->sized('g-security-edit', 'S', 6, 1)]))
        ->toBe([
            ['panel' => 'a-task', 'size' => 'L', 'cols' => 6, 'rows' => 1],
            ['panel' => 'g-security-edit', 'size' => 'L', 'cols' => 6, 'rows' => 1],
        ])
        ->and(array_column($panels->flush([$panels->sized('a-task', 'S', 6, 1), $panels->sized('tasks', 'L', 6, 4)]), 'rows'))->toBe([4, 4]);
});

test('a saved home layout keeps the panels, cards and buttons the viewer may use', function () {
    $user = User::factory()->role('Media Team')->create();
    homeWith($user, ['a-task', 'p-admin-accounts', 'a-transfer', 'g-security-edit', 'needs']);

    expect(placedItems($user))->toBe(['a-task', 'g-security-edit', 'needs']);
});

test('the home screen ships what stands for each sidebar page, so a drag carries its tile and only an allowed one', function () {
    $html = Livewire::actingAs(User::factory()->role('MEAL')->create())->test('pages::desk.index')->html();
    preg_match('/<script type="application\/json" data-home-routes>(.*?)<\/script>/s', $html, $match);
    $routes = json_decode($match[1], true);

    expect($routes)->toMatchArray(['admin.evidence-types.index' => 'p-admin-evidence-types', 'centers.index' => 'g-centers'])
        ->and($routes)->not->toContain('p-admin-accounts');
});

test('placing from outside the grid refuses what the viewer may not use and never stores a second copy', function () {
    $user = User::factory()->role('Team Member')->create();
    $home = app(HomeLayout::class);

    expect($home->place($user, 'p-admin-accounts'))->toBeFalse()
        ->and($home->place($user, 'nonsense'))->toBeFalse()
        ->and(SavedHomeLayout::query()->count())->toBe(0);

    homeWith($user, ['needs']);

    expect($home->place($user, 'needs'))->toBeTrue()
        ->and(placedItems($user))->toBe(['needs'])
        ->and(array_count_values(array_column(SavedHomeLayout::query()->sole()->layout, 'key'))['needs'])->toBe(1);
});

test('adding by route or by id puts the item on the home screen once, last, a button included', function () {
    $user = User::factory()->role('Super Admin')->create();
    homeWith($user, ['needs']);

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['route' => 'admin.sectors.index', 'placed' => true])->assertJson(['item' => 'p-admin-sectors', 'placed' => true]);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['route' => 'admin.sectors.index', 'placed' => true])->assertJson(['placed' => true]);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'a-task', 'placed' => true])->assertJson(['item' => 'a-task', 'placed' => true]);

    expect(placedItems($user))->toBe(['needs', 'p-admin-sectors', 'a-task'])
        ->and(SavedHomeLayout::query()->sole()->role)->toBe(HomeLayout::roleKey($user))
        ->and($user->fresh()->desk_layout)->toBeNull();
});

test('the home screen draws its buttons as app tiles beside its panels and page cards', function () {
    $user = User::factory()->role('Super Admin')->create();
    homeWith($user, ['a-task', 'g-security-edit', 'p-admin-evidence-types', 'needs']);

    Livewire::withoutLazyLoading();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-key="a-task"', false)
        ->assertSee('data-key="g-security-edit"', false)
        ->assertSee('class="hc-appcard"', false)
        ->assertSee(route('tasks.index', ['quick' => 'create']), false)
        ->assertDontSee('data-quick-access', false)
        ->assertSee('data-key="p-admin-evidence-types"', false)
        ->assertSee('data-card="admin.evidence-types.index"', false)
        ->assertSee('class="dk-tabs"', false)
        ->assertSee('data-home-routes', false);
});

test('add to desk puts an item on and takes it off, and only items the viewer may use', function () {
    $user = User::factory()->role('MEAL')->create();
    homeWith($user, ['needs']);

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['route' => 'admin.evidence-types.index'])
        ->assertOk()
        ->assertJson(['item' => 'p-admin-evidence-types', 'placed' => true]);
    expect(placedItems($user))->toContain('p-admin-evidence-types');

    // Asking for a state twice never flips it back.
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'p-admin-evidence-types', 'placed' => true])->assertJson(['placed' => true]);
    expect(placedItems($user))->toContain('p-admin-evidence-types');

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'p-admin-evidence-types'])->assertJson(['placed' => false]);
    expect(placedItems($user))->not->toContain('p-admin-evidence-types')
        ->and(collect(SavedHomeLayout::query()->sole()->layout)->firstWhere('key', 'p-admin-evidence-types')['hidden'])->toBeTrue();

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'p-admin-accounts'])->assertStatus(422);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'nonsense'])->assertStatus(422);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), [])->assertStatus(422);
});

test('a record page added from its tab puts its register on the desk', function () {
    $user = User::factory()->role('Super Admin')->create();
    homeWith($user, ['needs']);
    $task = Task::factory()->create();

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['url' => route('tasks.show', $task), 'placed' => true])
        ->assertOk()
        ->assertJson(['item' => 'tasks', 'placed' => true]);

    expect(placedItems($user))->toBe(['needs', 'tasks']);
});

test('a monthly or donor report added from its tab puts the Report Tracker on the desk', function (string $role) {
    $user = User::factory()->role($role)->create(['desk_layout' => [['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4]]]);

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['url' => route('monthly-reports.show', MonthlyReport::factory()->create()), 'placed' => true])
        ->assertOk()
        ->assertJson(['item' => 'tracker', 'placed' => true]);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['url' => route('donor-reports.show', DonorReport::factory()->create()), 'placed' => true])
        ->assertOk()
        ->assertJson(['item' => 'tracker', 'placed' => true]);

    expect(placedItems($user))->toContain('tracker');
})->with(['MEAL', 'Team Member']);

test('every register page offers "Add to desk" for what stands for it', function () {
    $this->actingAs(User::factory()->role('MEAL')->create())
        ->get(route('admin.evidence-types.index'))
        ->assertOk()
        ->assertSee('data-add-to-desk="admin.evidence-types.index"', false)
        ->assertSee('data-add-to-desk-choice="p-admin-evidence-types"', false)
        ->assertSee('data-add-to-desk-choice="g-admin-evidence-types"', false)
        ->assertSee('data-add-to-desk-choice="a-evidence-type"', false);
});
