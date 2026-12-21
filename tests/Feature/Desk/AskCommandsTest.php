<?php

use App\Support\Desk\AskCommands;
use App\Support\Home\HomeLayout;
use Illuminate\Support\Str;
use Modules\Core\Models\User;

test('the instant index holds only the pages and actions the viewer may use', function () {
    $index = fn (User $user): array => app(AskCommands::class)->for($user);
    $routes = fn (array $index): array => array_column($index['pages'], 'route');
    $actions = fn (array $index): array => array_column($index['actions'], 'item');

    $financial = $index(User::factory()->role('Financial')->create());
    $mediaTeam = $index(User::factory()->role('Media Team')->create());
    $teamMember = $index(User::factory()->role('Team Member')->create());

    expect($routes($financial))->toContain('transfers.index', 'admin.accounts.index')
        ->and($actions($financial))->toContain('a-transfer')
        ->and($routes($mediaTeam))->not->toContain('transfers.index', 'admin.accounts.index')
        ->and($actions($mediaTeam))->not->toContain('a-transfer')
        ->and($actions($mediaTeam))->toContain('a-task')
        ->and($actions($teamMember))->not->toContain('a-task');
});

test('each page carries what stands for it on the desk, and whether it is there', function () {
    $user = User::factory()->role('MEAL')->create();
    $home = app(HomeLayout::class);
    $home->store($user, array_map(fn (array $item): array => ['hidden' => $item['key'] !== 'p-admin-evidence-types'] + $item, $home->defaults($user)));
    $home->place($user, 'p-admin-evidence-types');
    $index = app(AskCommands::class)->for($user);
    $evidence = collect($index['pages'])->firstWhere('route', 'admin.evidence-types.index');

    expect($evidence['item'])->toBe('p-admin-evidence-types')
        ->and($evidence['kind'])->toBe('card')
        ->and($evidence['href'])->toBe(route('admin.evidence-types.index'))
        ->and($index['placed'])->toBe(['p-admin-evidence-types']);
});

test('the index reads both languages, normalised as the server reads them', function () {
    $index = app(AskCommands::class)->for(User::factory()->role('Super Admin')->create());
    $proposals = collect($index['pages'])->firstWhere('route', 'proposals.index');
    $newTask = collect($index['actions'])->firstWhere('key', 'task');

    expect(explode(' ', $proposals['words']))->toContain('proposals', 'مقترح', 'مقترحات', 'projects', 'مشروع')
        ->and(explode(' ', $newTask['words']))->toContain('task', 'مهمه', 'new', 'جديد')
        ->and($index['verbs']['desk'])->toContain('desk', 'مكتب')
        ->and($index['verbs']['add'])->toContain('pin', 'اضف')
        ->and($index['verbs']['create'])->toContain('new', 'جديد');
});

test('a page names where the index is and whose it is, without carrying it', function () {
    $user = User::factory()->role('MEAL')->create();
    $page = fn (User $viewer): string => $this->actingAs($viewer)->get(route('admin.evidence-types.index'))->assertOk()->getContent();
    $key = fn (string $html): string => Str::match('/data-ask-key="([^"]+)"/', $html);
    $html = $page($user);

    expect($html)->toContain('data-ask-index="'.route('desk.ask-index').'"')
        ->not->toContain('"otherLanguage"')
        ->and($key($html))->not->toBe('')->toBe($key($page($user)))
        ->not->toBe($key($page(User::factory()->role('MEAL')->create())));

    $user->assignRole('Financial');
    expect($key($page($user->fresh())))->not->toBe($key($html));
});

test('the index comes on its own, for the person asking only', function () {
    $media = User::factory()->role('Media Team')->create();

    $this->getJson(route('desk.ask-index'))->assertUnauthorized();

    $index = $this->actingAs($media)->getJson(route('desk.ask-index'))
        ->assertOk()
        ->assertJsonPath('user', $media->id)
        ->assertJsonPath('texts.recent', __('desk-workspace.ask.recent'))
        ->json('index');

    expect(array_column($index['pages'], 'route'))->toContain('dashboard')->not->toContain('transfers.index');
});
