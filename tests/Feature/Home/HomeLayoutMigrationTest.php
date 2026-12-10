<?php

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Home\HomeLayout;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;

/**
 * @param  list<array<string, mixed>>  $deskLayout
 */
function giveDeskLayout(User $user, array $deskLayout): void
{
    DB::table('users')->where('id', $user->getKey())->update(['desk_layout' => json_encode($deskLayout)]);
}

function runDeskLayoutCopy(string $direction = 'up'): void
{
    $migration = require database_path('migrations/2026_12_10_131333_copy_desk_layouts_into_home_layouts.php');
    $migration->{$direction}();
}

/**
 * @return list<array<string, mixed>>|null
 */
function homeLayoutOf(User $user, string $role): ?array
{
    return SavedHomeLayout::query()->where('user_id', $user->getKey())->where('role', $role)->first()?->layout;
}

test('a Desk layout becomes the home layout of the first role, in order, at its sizes, and the home engine accepts it', function () {
    $user = userWithRole('Team Member');
    giveDeskLayout($user, [
        ['panel' => 'tasks', 'size' => 'L', 'cols' => 6, 'rows' => 4],
        ['panel' => 'nonsense', 'size' => 'M'],
        ['panel' => 'coming', 'size' => 'S'],
        ['panel' => 'tasks', 'size' => 'M'],
        ['panel' => 'g-waiting', 'size' => 'S', 'cols' => 3, 'rows' => 1],
        ['panel' => 'needs', 'size' => 'XL'],
    ]);
    $home = app(HomeLayout::class);

    runDeskLayoutCopy();

    $stored = homeLayoutOf($user, 'Team Member');

    expect(array_column($stored, 'key'))->toBe(['tasks', 'coming', 'g-waiting', 'needs'])
        ->and($stored[0])->toEqual(['key' => 'tasks', 'size' => '6x4', 'pinned' => false, 'hidden' => false])
        ->and($stored[1]['size'])->toBe($home->size('coming', '3x'.explode('x', $home->defaultSize('coming'))[1]))
        ->and($stored[2]['size'])->toBe('1x1')
        ->and($stored[3]['size'])->toBe($home->size('needs', '12x'.explode('x', $home->defaultSize('needs'))[1]));

    $clean = $home->clean($user, $stored);
    $shown = array_values(array_filter($clean, fn (array $item): bool => ! $item['hidden']));

    expect(array_column($clean, 'key'))->toContain('tasks', 'coming', 'needs')
        ->and(array_column($shown, 'key'))->toContain('tasks', 'needs')
        ->and($clean[array_search('tasks', array_column($clean, 'key'), true)]['size'])->toBe('6x4');
});

test('a person who already has a home layout under that role keeps it, and running again changes nothing', function () {
    $kept = userWithRole('Team Member');
    $fresh = userWithRole('Team Member');
    giveDeskLayout($kept, [['panel' => 'tasks', 'size' => 'L']]);
    giveDeskLayout($fresh, [['panel' => 'tasks', 'size' => 'L']]);
    $own = [['key' => 'needs', 'size' => '6x4', 'pinned' => true, 'hidden' => false]];
    SavedHomeLayout::factory()->create(['user_id' => $kept->getKey(), 'role' => 'Team Member', 'layout' => $own]);

    runDeskLayoutCopy();
    $afterFirst = homeLayoutOf($fresh, 'Team Member');
    runDeskLayoutCopy();

    expect(homeLayoutOf($kept, 'Team Member'))->toEqual($own)
        ->and(homeLayoutOf($fresh, 'Team Member'))->toEqual($afterFirst)
        ->and(SavedHomeLayout::query()->count())->toBe(2);
});

test('a person without a role, without a Desk layout or with nothing usable on it gets no home layout', function () {
    $roleless = User::factory()->create();
    $untouched = userWithRole('Team Member');
    $unusable = userWithRole('Financial');
    giveDeskLayout($roleless, [['panel' => 'tasks', 'size' => 'L']]);
    giveDeskLayout($unusable, [['panel' => 'nonsense', 'size' => 'L'], 'garbage']);

    runDeskLayoutCopy();

    expect(SavedHomeLayout::query()->count())->toBe(0);
});

test('rolling back removes the layouts it made and leaves every Desk layout alone', function () {
    $user = userWithRole('Team Member');
    $other = userWithRole('Financial');
    giveDeskLayout($user, [['panel' => 'tasks', 'size' => 'L']]);
    SavedHomeLayout::factory()->create(['user_id' => $other->getKey(), 'role' => 'Financial']);
    runDeskLayoutCopy();

    runDeskLayoutCopy('down');

    expect(homeLayoutOf($user, 'Team Member'))->toBeNull()
        ->and(homeLayoutOf($other, 'Financial'))->not->toBeNull()
        ->and(json_decode(DB::table('users')->where('id', $user->getKey())->value('desk_layout'), true))->toEqual([['panel' => 'tasks', 'size' => 'L']]);
});
