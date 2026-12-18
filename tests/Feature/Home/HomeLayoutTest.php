<?php

use App\Models\Role;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Modules\Core\Models\User;
use Spatie\Permission\PermissionRegistrar;

dataset('hub roles', ['General Manager', 'Public Relations Manager', 'Public Relations', 'MEAL', 'Financial', 'Managers', 'Media Team', 'Team Member']);

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function homeItem(string $key, string $size = '6x4', array $extra = []): array
{
    return ['key' => $key, 'size' => $size, 'pinned' => false, 'hidden' => false, ...$extra];
}

test('each hub role starts from its own Desk layout, only with what it may see, and the rest hidden', function (string $role) {
    $user = userWithRole($role);
    $layout = app(HomeLayout::class)->clean($user, null);
    $available = array_keys(app(Panels::class)->availableTo($user));
    $shown = array_column(array_filter($layout, fn (array $item): bool => ! $item['hidden']), 'key');
    $roleLayout = array_column(app(Panels::class)->defaultLayoutFor($user), 'panel');

    expect(array_column($layout, 'key'))->toEqualCanonicalizing($available)
        ->and($shown)->toBe(array_values(array_intersect($roleLayout, $available)))
        ->and($shown[0])->toBe('hr-glance')
        ->and($shown)->toContain('needs')
        ->and($layout[0])->toHaveKeys(['key', 'size', 'pinned', 'hidden']);
})->with('hub roles');

test('a stored layout drops forbidden, unknown and repeated tiles, keeps sizes in bounds and puts pinned tiles first', function () {
    $user = userWithRole('Team Member');

    $layout = app(HomeLayout::class)->clean($user, [
        homeItem('money'),
        homeItem('nonsense'),
        'not an item',
        homeItem('tasks', '99x99'),
        homeItem('tasks', '3x3'),
        homeItem('coming', 'big'),
        homeItem('projects', '0x0', ['pinned' => true]),
    ]);
    $keys = array_column($layout, 'key');

    expect($keys)->not->toContain('money', 'nonsense')
        ->and(array_count_values($keys)['tasks'])->toBe(1)
        ->and(array_slice($keys, 0, 6))->toBe(['projects', 'hr-glance', 'needs', 'overdue', 'tasks', 'coming'])
        ->and($layout[0])->toMatchArray(['size' => '1x1', 'pinned' => true])
        ->and($layout[4]['size'])->toBe('12x8')
        ->and($layout[5]['size'])->toBe(app(HomeLayout::class)->defaultSize('coming'));
});

test('a tile new to the catalogue joins a saved layout at the end, hidden unless the role shows it by default', function () {
    $user = userWithRole('Team Member');
    $tiles = app(HomeLayout::class);

    $layout = $tiles->clean($user, [homeItem('needs'), homeItem('overdue')]);
    $defaultHidden = array_column($tiles->defaults($user), 'hidden', 'key');

    expect(array_column($layout, 'key'))->toEqualCanonicalizing(array_keys(app(Panels::class)->availableTo($user)))
        ->and(array_slice(array_column($layout, 'key'), 0, 3))->toBe(['hr-glance', 'needs', 'overdue']);

    foreach (array_slice($layout, 3) as $item) {
        expect($item['hidden'])->toBe($defaultHidden[$item['key']]);
    }
});

test('a shown tile keeps its cell and size by hand; a bad cell or a hidden tile\'s cell is dropped', function () {
    $user = userWithRole('Team Member');

    $layout = collect(app(HomeLayout::class)->clean($user, [
        homeItem('needs', '6x4', ['pinned' => true, 'at' => [3, 2], 'fixed' => true]),
        homeItem('overdue', '6x4', ['at' => [12, 0]]),
        homeItem('tasks', '6x4', ['at' => ['x' => 1, 'y' => 1]]),
        homeItem('coming', '6x4', ['hidden' => true, 'min' => true, 'at' => [1, 1]]),
        homeItem('projects', '6x4', ['at' => [1, 1, 1]]),
    ]))->keyBy('key');

    expect($layout['needs'])->toMatchArray(['at' => [3, 2], 'fixed' => true, 'pinned' => true])
        ->and($layout['overdue'])->not->toHaveKey('at')
        ->and($layout['tasks'])->not->toHaveKey('at')
        ->and($layout['coming'])->toMatchArray(['hidden' => true, 'min' => true])->not->toHaveKey('at')
        ->and($layout['projects'])->not->toHaveKey('at');
});

test('a tile goes from a saved layout once the role loses the permission behind it', function () {
    $user = userWithRole('Financial');
    $tiles = app(HomeLayout::class);

    expect(array_column($tiles->clean($user, [homeItem('money')]), 'key'))->toContain('money');

    Role::findByName('Financial', 'web')->revokePermissionTo('transfers.view');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user = User::query()->findOrFail($user->getKey());

    expect(array_column(app(HomeLayout::class)->clean($user, [homeItem('money')]), 'key'))->not->toContain('money');
});

test('buttons are apps, cards are widgets, and each knows its bounds and component', function () {
    $tiles = app(HomeLayout::class);

    expect($tiles->isApp('a-task'))->toBeTrue()
        ->and($tiles->isApp('g-tasks-index'))->toBeTrue()
        ->and($tiles->isApp('needs'))->toBeFalse()
        ->and($tiles->isWidget('needs'))->toBeTrue()
        ->and($tiles->isWidget('a-task'))->toBeFalse()
        ->and($tiles->bounds('a-task'))->toBe(['min' => [1, 1], 'max' => [12, 8], 'card' => [3, 3]])
        ->and($tiles->bounds('needs'))->toHaveKeys(['min', 'max', 'card', 'full'])
        ->and($tiles->component('needs'))->toBe('desk.panels.needs')
        ->and($tiles->component('a-task'))->toBeNull()
        ->and(HomeLayout::keyOf('desk.panels.needs'))->toBe('needs')
        ->and($tiles->size('needs', '2x1'))->toBe('2x1');
});

test('the groups filter holds what may be waiting and each tile under its page\'s group', function () {
    $user = userWithRole('Financial');

    $groups = app(HomeLayout::class)->groupTiles($user);

    expect($groups)->not->toBeEmpty()
        ->and(collect($groups)->every(fn (array $keys): bool => in_array('needs', $keys, true)))->toBeTrue()
        ->and(collect($groups)->flatten()->contains('money'))->toBeTrue();
});

test('the role key is the role viewed as, else the first real role, else none', function () {
    expect(HomeLayout::roleKey(userWithRole('MEAL')))->toBe('MEAL')
        ->and(HomeLayout::roleKey(User::factory()->create()))->toBe('none');
});
