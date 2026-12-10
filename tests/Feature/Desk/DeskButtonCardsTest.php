<?php

use App\Support\Desk\AskCommands;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\User;

/**
 * @return list<string>
 */
function deskCardIds(User $user): array
{
    return array_column(app(Panels::class)->layoutFor($user->fresh()), 'panel');
}

/**
 * The tiles shown on the person's home screen, in order.
 *
 * @return list<string>
 */
function homeTileIds(User $user): array
{
    $home = app(HomeLayout::class);
    $home->forgetStored($user);

    return $home->shown($user->fresh());
}

function homeWithNeedsOnly(User $user): void
{
    $home = app(HomeLayout::class);
    $hidden = array_map(fn (array $item): array => ['hidden' => true, 'pinned' => false] + $item, array_filter($home->defaults($user), fn (array $item): bool => $item['key'] !== 'needs'));

    $home->store($user, [['key' => 'needs', 'size' => '12x4', 'pinned' => false, 'hidden' => false], ...array_values($hidden)]);
}

function runQuickAccessMigration(): void
{
    (require database_path('migrations/2026_12_02_143815_move_desk_quick_access_onto_desk_layout.php'))->up();
}

/**
 * @param  array<mixed>|string  $value
 */
function storeOldQuickAccess(User $user, array|string $value): void
{
    DB::table('users')->where('id', $user->id)->update(['desk_quick_access' => is_string($value) ? $value : json_encode($value)]);
}

test('a button added from the ask bar or the sidebar "+" becomes a tile on the home screen and draws as an app card', function () {
    $user = User::factory()->role('Financial')->create();
    homeWithNeedsOnly($user);

    // The Ask bar's "add" rows place by id, the sidebar "+" by route (desk-items.js), both through the toggle.
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'a-transfer', 'placed' => true])->assertJson(['placed' => true]);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['route' => 'security.edit', 'placed' => true])->assertJson(['item' => 'g-security-edit', 'placed' => true]);

    expect(homeTileIds($user))->toBe(['needs', 'a-transfer', 'g-security-edit'])
        ->and(app(AskCommands::class)->for($user->fresh())['placed'])->toContain('a-transfer', 'g-security-edit');

    $this->actingAs($user->fresh())->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-key="a-transfer"', false)
        ->assertSee('data-key="g-security-edit"', false)
        ->assertSee('class="hc-appcard"', false)
        ->assertDontSee('data-quick-access', false);
});

test('Add offers a button that is not on the home screen, and saving the layout keeps it as a tile', function () {
    $user = User::factory()->role('Financial')->create();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee("add('a-agreement')", false)
        ->assertDontSee('data-quick-items', false);

    homeWithNeedsOnly($user);
    $layout = [['key' => 'a-agreement', 'size' => '3x3', 'pinned' => false, 'hidden' => false], ...array_values(array_filter(app(HomeLayout::class)->stored($user) ?? [], fn (array $item): bool => $item['key'] !== 'a-agreement'))];

    Livewire::actingAs($user)->test('pages::desk.index')->call('saveLayout', $layout);

    expect(homeTileIds($user))->toBe(['a-agreement', 'needs']);
});

test('add to desk puts a button on the desk and takes it off, asking for a state never flips it', function () {
    $user = User::factory()->role('Financial')->create();
    homeWithNeedsOnly($user);

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'a-transfer'])
        ->assertOk()
        ->assertExactJson(['item' => 'a-transfer', 'title' => __('desk.ask_new.transfer'), 'placed' => true]);
    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'a-transfer', 'placed' => true])->assertJson(['placed' => true]);

    expect(homeTileIds($user))->toBe(['needs', 'a-transfer']);

    $this->actingAs($user)->postJson(route('desk.items.toggle'), ['item' => 'a-transfer'])->assertJson(['placed' => false]);

    expect(homeTileIds($user))->toBe(['needs']);
});

test('the migration moves what each person kept in quick access onto their desk as button cards, once', function () {
    $saved = User::factory()->role('Financial')->create(['desk_layout' => [
        ['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4],
        ['panel' => 'a-transfer', 'size' => 'S', 'cols' => 4, 'rows' => 1],
    ]]);
    $onDefault = User::factory()->role('Financial')->create();
    storeOldQuickAccess($saved, ['go:transfers.index', 'new:transfer', 'new:agreement', 'go:transfers.index', 42]);
    storeOldQuickAccess($onDefault, ['go:calendar.index']);

    runQuickAccessMigration();
    runQuickAccessMigration();

    $starting = array_column(app(Panels::class)->defaultLayoutFor($onDefault), 'panel');

    expect(array_column($saved->fresh()->desk_layout, 'panel'))->toBe(['needs', 'a-transfer', 'g-transfers', 'a-agreement'])
        ->and(deskCardIds($saved))->toBe(['needs', 'a-transfer', 'g-transfers', 'a-agreement'])
        ->and(array_column($onDefault->fresh()->desk_layout, 'panel'))->toBe([...$starting, 'g-calendar'])
        ->and(DB::table('users')->whereNotNull('desk_quick_access')->count())->toBe(0);
});

test('the HR inbox kept in quick access lands on the desk as the Waiting on me card', function () {
    $user = User::factory()->role('Financial')->create(['desk_layout' => [['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4]]]);
    storeOldQuickAccess($user, ['go:hr.inbox', 'go:waiting.index']);

    runQuickAccessMigration();

    expect(array_column($user->fresh()->desk_layout, 'panel'))->toBe(['needs', 'g-waiting'])
        ->and(deskCardIds($user))->toBe(['needs', 'g-waiting']);
});

test('an HR inbox card already on a desk becomes Waiting on me once, without a second copy', function () {
    $migration = require database_path('migrations/2026_12_02_171901_replace_hr_inbox_desk_card_with_waiting_on_me.php');
    $needs = ['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4];
    $inbox = ['panel' => 'g-hr-inbox', 'size' => 'S', 'cols' => 4, 'rows' => 1];
    $alone = User::factory()->role('Financial')->create(['desk_layout' => [$inbox, $needs]]);
    $both = User::factory()->role('Financial')->create(['desk_layout' => [$needs, ['panel' => 'g-waiting', 'size' => 'S'], $inbox]]);
    $untouched = User::factory()->role('Financial')->create(['desk_layout' => [$needs]]);

    $migration->up();
    $migration->up();

    expect($alone->fresh()->desk_layout)->toEqual([['panel' => 'g-waiting', 'size' => 'S', 'cols' => 4, 'rows' => 1], $needs])
        ->and(array_column($both->fresh()->desk_layout, 'panel'))->toBe(['needs', 'g-waiting'])
        ->and($untouched->fresh()->desk_layout)->toEqual([$needs]);
});

test('old quick access values never break the desk, and what the viewer may not open stays off it', function () {
    $broken = User::factory()->role('Financial')->create();
    $forbidden = User::factory()->role('Media Team')->create(['desk_layout' => [['panel' => 'needs', 'size' => 'XL', 'cols' => 12, 'rows' => 4]]]);
    storeOldQuickAccess($broken, '"not a list"');
    storeOldQuickAccess($forbidden, ['go:transfers.index', 'new:task']);

    $this->actingAs($broken)->get(route('dashboard'))->assertOk()->assertDontSee('data-quick-access', false);

    runQuickAccessMigration();

    expect($broken->fresh()->desk_layout)->toBeNull()
        ->and(deskCardIds($forbidden))->toBe(['needs', 'a-task']);

    $this->actingAs($forbidden->fresh())->get(route('dashboard'))->assertOk()->assertDontSee('data-key="g-transfers"', false);
});
