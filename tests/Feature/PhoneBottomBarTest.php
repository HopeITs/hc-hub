<?php

use App\Support\Desk\Destinations;
use App\Support\Desk\Shortcuts;
use Modules\Core\Models\User;

/**
 * What the phone bottom bar (task 7.8) offers a person: the places and the "New" actions in the page's HTML.
 *
 * @return array{places: list<string>, actions: list<string>, html: string}
 */
function phoneBarFor(User $user, $test): array
{
    $html = $test->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    preg_match_all('/data-phone-link="([^"]+)"/', $html, $places);
    preg_match_all('/data-phone-action="([^"]+)"/', $html, $actions);

    return ['places' => $places[1], 'actions' => $actions[1], 'html' => $html];
}

dataset('phone bar roles', [
    'Team Member' => ['Team Member', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], []],
    'Task Viewer' => ['Task Viewer', ['dashboard', 'security.edit'], []],
    'Media Team' => ['Media Team', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'report']],
    'MEAL' => ['MEAL', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'report', 'evidence-type', 'sector', 'narrative-question']],
    'Managers' => ['Managers', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'report', 'risk', 'annual-plan', 'strategy']],
    'Financial' => ['Financial', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'proposal', 'donor', 'agreement', 'transfer', 'account']],
    'Public Relations Manager' => ['Public Relations Manager', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'proposal', 'report', 'donor', 'agreement']],
    'General Manager' => ['General Manager', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'proposal', 'report', 'donor', 'agreement', 'transfer', 'risk', 'indicator', 'result', 'annual-plan', 'strategy', 'account', 'library-entry', 'sector', 'user']],
    'Super Admin' => ['Super Admin', ['dashboard', 'tasks.index', 'calendar.index', 'security.edit'], ['task', 'proposal', 'report', 'donor', 'agreement', 'transfer', 'risk', 'indicator', 'target', 'result', 'annual-plan', 'strategy', 'account', 'library-entry', 'evidence-type', 'sector', 'narrative-question', 'user']],
]);

test('each role sees only its own places and New actions on the phone bar', function (string $role, array $places, array $actions) {
    $user = User::factory()->role($role)->create();
    $bar = phoneBarFor($user, $this);

    expect($bar['places'])->toBe($places)
        ->and($bar['actions'])->toBe($actions);

    // The same permission checks as the sidebar link and the Desk's own buttons.
    $sidebar = array_column(app(Destinations::class)->for($user), 'route');

    foreach ($bar['places'] as $route) {
        expect($sidebar)->toContain($route);
    }

    expect(array_column(app(Shortcuts::class)->actionsFor($user), 'key'))->toBe($actions);

    $this->assertSame($actions !== [], str_contains($bar['html'], 'data-phone-new'));
})->with('phone bar roles');

test('a role that may not open a page or start something does not see it on the bar', function () {
    $bar = phoneBarFor(User::factory()->role('Team Member')->create(), $this);

    expect($bar['places'])->not->toContain('projects.index')
        ->and($bar['actions'])->not->toContain('transfer', 'proposal', 'user');

    $viewer = phoneBarFor(User::factory()->role('Task Viewer')->create(), $this);

    expect($viewer['places'])->not->toContain('tasks.index', 'calendar.index');
});

test('the bar marks the current page and lies under 768px only', function () {
    $user = User::factory()->role('General Manager')->create();

    $html = $this->actingAs($user)->get(route('tasks.index'))->assertOk()->getContent();

    expect($html)->toContain('data-phone-bar')
        ->and($html)->toMatch('/aria-current="page"[^>]*data-phone-link="tasks.index"/')
        ->and($html)->toContain('data-phone-new');

    $css = file_get_contents(base_path('resources/css/desk-shell.css'));

    expect($css)->toContain('@media (max-width: 767px) {')
        ->and($css)->toContain('.dk-phonebar { display: none; }')
        ->and($css)->toContain('env(safe-area-inset-bottom');
});

test('the phone bar and its New sheet speak Arabic and mirror in a right-to-left page', function () {
    $user = User::factory()->role('General Manager')->create();
    $user->forceFill(['locale' => 'ar'])->save();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee(__('navigation.phone_new_label', locale: 'ar'))
        ->assertSee(__('navigation.phone_new_title', locale: 'ar'))
        ->assertSee(__('desk.ask_new.task', locale: 'ar'));
});
