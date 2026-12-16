<?php

use App\Support\Desk\Shortcuts;
use App\Support\Modules\Contracts\QuickActionSource;
use App\Support\Modules\ModuleRegistry;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Permission;
use Tests\Fixtures\Modules\Sample\SampleQuickActions;
use Tests\Fixtures\Modules\Sample\SampleServiceProvider;

/*
| hub-nav N05 (D15): a module adds its own "New …" actions through
| QuickActionSource, and Shortcuts offers them after the central ones by the
| same rule: the module's rule says yes AND the page it opens lets the viewer
| in. The fake source is the Sample module (tests/Fixtures/Modules/Sample).
*/

beforeEach(function (): void {
    $this->app->register(SampleServiceProvider::class);
    $this->app['router']->getRoutes()->refreshNameLookups();
});

/**
 * Registers a source whose only action uses the given key.
 */
function registerQuickActionWithKey(string $key): void
{
    $source = new class($key) implements QuickActionSource
    {
        public function __construct(private readonly string $key) {}

        public function actions(): array
        {
            return [['key' => $this->key, 'route' => 'sample.index', 'icon' => 'plus', 'label' => 'Clash', 'allows' => fn (User $user): bool => true]];
        }
    };

    app()->instance($source::class, $source);
    app(ModuleRegistry::class)->addQuickActions($source::class);
}

test('a module action shows to a user its rule allows, follows the central ones and opens its register to create', function () {
    $user = userWithRole('Media Team');
    $user->givePermissionTo(Permission::findOrCreate(SampleQuickActions::CreateAbility));

    $actions = app(Shortcuts::class)->actionsFor($user);

    expect($actions)->toHaveKey('a-sample-new')
        ->and($actions['a-sample-new'])->toMatchArray([
            'id' => 'a-sample-new',
            'key' => 'sample-new',
            'kind' => 'action',
            'label' => 'New sample',
            'route' => 'sample.index',
            'href' => route('sample.index', ['quick' => 'create']),
        ])
        ->and(array_search('a-sample-new', array_keys($actions), true))->toBeGreaterThan(array_search('a-task', array_keys($actions), true))
        ->and(app(Shortcuts::class)->find($user, 'a-sample-new'))->not->toBeNull();
});

test('a direct module action opens its route as it is', function () {
    $user = userWithRole('Team Member');
    $user->givePermissionTo(Permission::findOrCreate(SampleQuickActions::CreateAbility));

    expect(app(Shortcuts::class)->actionsFor($user)['a-sample-page']['href'])->toBe(route('sample.index'));
});

test('a module action is not offered to a user its rule refuses, and follows a change of access in the same request', function () {
    $user = userWithRole('Team Member');
    $shortcuts = app(Shortcuts::class);

    expect($shortcuts->actionsFor($user))->not->toHaveKeys(['a-sample-new', 'a-sample-page']);

    $user->givePermissionTo(Permission::findOrCreate(SampleQuickActions::CreateAbility));

    expect($shortcuts->actionsFor($user))->toHaveKeys(['a-sample-new', 'a-sample-page']);

    $user->revokePermissionTo(SampleQuickActions::CreateAbility);

    expect($shortcuts->actionsFor($user))->not->toHaveKeys(['a-sample-new', 'a-sample-page']);
});

test('a module action whose rule says yes is still hidden from a user the page it opens refuses', function () {
    $user = userWithRole('Team Member');
    $shortcuts = app(Shortcuts::class);

    expect($user->can('donors.view'))->toBeFalse()
        ->and($shortcuts->actionsFor($user))->not->toHaveKey('a-sample-donor');

    $user->givePermissionTo('donors.view');

    expect($shortcuts->actionsFor($user))->toHaveKey('a-sample-donor');
});

test('a module key that is a central action key throws', function () {
    registerQuickActionWithKey('task');

    app(Shortcuts::class)->actionsFor(userWithRole('Team Member'));
})->throws(LogicException::class, 'The quick action key "task"');

test('a module key another module already uses throws', function () {
    registerQuickActionWithKey('sample-new');

    app(Shortcuts::class)->actionsFor(userWithRole('Team Member'));
})->throws(LogicException::class, 'The quick action key "sample-new"');

/*
| HR's five actions (D14). HR's roles get their permissions from hub:import-hr,
| not the seeder, so each user here is given hc-hr's set for the pages.
*/

/**
 * A user of the given role, linked to an employee, holding the given HR permissions.
 *
 * @param  list<string>  $permissions
 */
function hrActionUser(string $role, array $permissions): User
{
    $user = userWithRole($role, insertHrEmployee());

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

/**
 * The HR action ids the user is offered.
 *
 * @return list<string>
 */
function hrActionIds(User $user): array
{
    return array_values(array_filter(array_keys(app(Shortcuts::class)->actionsFor($user)), fn (string $id): bool => str_starts_with($id, 'a-hr-')));
}

dataset('hr action roles', [
    'national HR sees all five' => ['HR-SYR', ['a-hr-leave', 'a-hr-leave-for-employee', 'a-hr-employee', 'a-hr-contract', 'a-hr-news']],
    'the general manager: no leave for others, no pay' => ['General Manager', ['a-hr-leave', 'a-hr-employee', 'a-hr-news']],
    'a manager: no leave for others, no pay' => ['Managers', ['a-hr-leave', 'a-hr-employee', 'a-hr-news']],
    'an employee who may not post news' => ['Team Member', ['a-hr-leave', 'a-hr-employee']],
]);

test('each HR action shows by hc-hr\'s rule for it', function (string $role, array $expected) {
    $user = hrActionUser($role, [
        'leaves.create', 'leaves.view-own', 'leaves.view-all', 'employees.create', 'employees.view',
        'contracts.create', 'contracts.view', 'news.create', 'news.view',
    ]);

    expect(hrActionIds($user))->toBe($expected);
})->with('hr action roles');

test('the super admin gets leave for an employee but never the contract action, since pay is hidden from them', function () {
    expect(hrActionIds(hrActionUser('Super Admin', [])))->toContain('a-hr-leave-for-employee')
        ->not->toContain('a-hr-contract');
});

test('an HR action needs its permissions, and new leave needs the user to be staff', function () {
    expect(hrActionIds(hrActionUser('HR-SYR', ['leaves.view-own', 'leaves.view-all', 'employees.view', 'contracts.view', 'news.view'])))->toBe([])
        ->and(hrActionIds(tap(userWithRole('Team Member'), fn (User $user) => $user->forceFill(['employee_id' => null])->save())->givePermissionTo(['leaves.create', 'leaves.view-own'])))->toBe([]);
});

test('HR actions carry their label in both languages and open the right page', function () {
    $user = hrActionUser('HR-SYR', ['leaves.create', 'leaves.view-own', 'contracts.create', 'contracts.view', 'news.create', 'news.view']);

    $actions = app(Shortcuts::class)->actionsFor($user);

    expect($actions['a-hr-leave'])->toMatchArray(['label' => 'New leave', 'href' => route('hr.leave.index', ['quick' => 'create'])])
        ->and($actions['a-hr-contract']['href'])->toBe(route('hr.contracts.index', ['quick' => 'create']))
        ->and($actions['a-hr-news'])->toMatchArray(['label' => 'New news post', 'href' => route('hr.news.create')]);

    app()->setLocale('ar');

    expect(app(Shortcuts::class)->actionsFor($user)['a-hr-leave']['label'])->toBe('إجازة جديدة');
});

test('new leave opens the leave page ready to create', function () {
    $user = hrActionUser('HR-SYR', ['leaves.create', 'leaves.view-own']);

    $this->actingAs($user)
        ->get(app(Shortcuts::class)->actionsFor($user)['a-hr-leave']['href'])
        ->assertOk()
        ->assertSee('data-quick-create', false);
});
