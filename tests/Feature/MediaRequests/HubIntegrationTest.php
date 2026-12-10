<?php

use App\Models\Activity;
use App\Notifications\SubjectLinks;
use App\Support\Desk\Destinations;
use App\Support\Desk\Panels;
use App\Support\Modules\ModuleRegistry;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;
use Modules\MediaRequests\Notifications\MediaRequestNotices;
use Modules\MediaRequests\Support\Desk\MediaPanels;
use Modules\MediaRequests\Support\Inbox\MediaRequestWorkItems;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The module inside the hub (M12): sidebar pages per role, Desk cards, Waiting
| on me, the Ask bar and where a notification leads.
*/

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'approver' => userWithRole('Managers', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'other' => userWithRole('Team Member', insertHrEmployee()),
        'nobody' => User::factory()->create(),
    ];
    $this->program = Program::factory()->create(['manager_id' => $this->people['approver']->employee_id]);
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function hubRequest(S $status, string $title, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'title' => $title,
        'status' => $status,
        'status_changed_at' => now()->subDays(2),
        'media_approved_at' => now(),
        ...$attributes,
    ]));
}

/**
 * @return list<string> the media routes the sidebar offers the user
 */
function hubSidebarRoutes(User $user): array
{
    return collect(app(Destinations::class)->sidebarFor($user))
        ->flatMap(fn (array $group): array => array_column($group['items'], 'route'))
        ->filter(fn (string $route): bool => str_starts_with($route, 'media-requests.'))
        ->values()
        ->all();
}

/**
 * @return list<string> the titles a media Desk card lists for the user
 */
function hubCardTitles(User $user, string $card): array
{
    $source = app(MediaPanels::class)->forUser($user, $card);

    return $source === null ? [] : $source->rows($user)->pluck('title')->all();
}

test('the sidebar offers each role only the media pages it may open', function (string $who, array $routes) {
    expect(hubSidebarRoutes($this->people[$who]))->toEqualCanonicalizing($routes);
})->with([
    'requester' => ['requester', ['media-requests.index', 'media-requests.approvals', 'media-requests.drive', 'media-requests.proofreader', 'media-requests.pack']],
    'program approver' => ['approver', ['media-requests.index', 'media-requests.approvals', 'media-requests.drive', 'media-requests.proofreader', 'media-requests.pack']],
    'media member' => ['member', ['media-requests.index', 'media-requests.approvals', 'media-requests.drive', 'media-requests.board', 'media-requests.proofreader', 'media-requests.pack', 'media-requests.stats']],
    'media manager' => ['manager', ['media-requests.index', 'media-requests.approvals', 'media-requests.drive', 'media-requests.board', 'media-requests.proofreader', 'media-requests.pack', 'media-requests.stats']],
    'no permissions' => ['nobody', []],
]);

test('the team pages answer the team and refuse everyone else at the route', function () {
    foreach (['board', 'stats'] as $page) {
        $this->actingAs($this->people['member'])->get(route('media-requests.'.$page))->assertOk();
        $this->actingAs($this->people['requester'])->get(route('media-requests.'.$page))->assertForbidden();
        $this->actingAs($this->people['approver'])->get(route('media-requests.'.$page))->assertForbidden();
    }
});

test('Waiting on me lists media requests with the approvals page count', function () {
    hubRequest(S::ProgramApproval, 'Poster for the program');
    hubRequest(S::MediaApproval, 'Video for media');
    $source = app(MediaRequestWorkItems::class);

    expect(array_map(fn ($registered): string => $registered->key(), app(ModuleRegistry::class)->workItemSources()))->toContain('media-requests')
        ->and($source->allows($this->people['approver']))->toBeTrue()
        ->and($source->allows($this->people['nobody']))->toBeFalse()
        ->and($source->count($this->people['approver']))->toBe(1)
        ->and(array_column($source->items($this->people['approver']), 'title'))->toBe(['Poster for the program'])
        ->and($source->count($this->people['manager']))->toBe(2)
        ->and(array_column($source->items($this->people['manager']), 'href'))->toContain(route('media-requests.show', MediaRequest::query()->where('title', 'Video for media')->first()));
});

test('the Desk cards show each role its own requests, its waiting items and the team workload', function () {
    hubRequest(S::ProgramApproval, 'Poster for the program');
    hubRequest(S::InProgress, 'Being designed', ['assignee_id' => $this->people['member']->employee_id]);
    hubRequest(S::Delivered, 'Already delivered');
    hubRequest(S::ProgramApproval, 'Someone elses', ['requester_id' => $this->people['other']->employee_id]);

    expect(hubCardTitles($this->people['requester'], 'media-mine'))->toEqualCanonicalizing(['Poster for the program', 'Being designed'])
        ->and(hubCardTitles($this->people['requester'], 'media-waiting'))->toBe([])
        ->and(hubCardTitles($this->people['approver'], 'media-waiting'))->toEqualCanonicalizing(['Poster for the program', 'Someone elses'])
        ->and(hubCardTitles($this->people['approver'], 'media-workload'))->toBe([])
        ->and(hubCardTitles($this->people['member'], 'media-workload'))->toContain($this->people['member']->name)
        ->and(hubCardTitles($this->people['manager'], 'media-workload'))->toContain($this->people['member']->name)
        ->and(hubCardTitles($this->people['nobody'], 'media-mine'))->toBe([]);

    $figures = collect(app(MediaPanels::class)->forUser($this->people['member'], 'media-workload')->figures($this->people['member']))->pluck('value', 'label');

    expect($figures[__('media_requests_desk.figures.in_work')])->toBe('1');
});

test('the cards are Desk panels the registry offers by the same rule', function () {
    $offered = fn (string $who): array => array_keys(array_filter(app(Panels::class)->availableTo($this->people[$who]), fn (array $panel): bool => str_starts_with($panel['id'], 'media-')));

    expect($offered('member'))->toEqualCanonicalizing(['media-waiting', 'media-mine', 'media-workload'])
        ->and($offered('requester'))->toEqualCanonicalizing(['media-waiting', 'media-mine'])
        ->and($offered('nobody'))->toBe([]);

    Livewire::actingAs($this->people['approver'])->test('media-requests::desk.card', ['card' => 'media-waiting'])->assertOk();
    Livewire::actingAs($this->people['requester'])->test('media-requests::desk.card', ['card' => 'media-workload'])->assertSee(__('media_requests_desk.unavailable'));
});

test('Ask finds a request by reference or title, only for people who may open it', function () {
    $request = hubRequest(S::ProgramApproval, 'Ramadan campaign poster');
    $ask = fn (User $user, string $query): array => collect(Livewire::actingAs($user)->test('desk.ask')->set('query', $query)->instance()->results['groups'])
        ->firstWhere('source', 'media-requests')['items'] ?? [];

    foreach (['requester', 'approver', 'member', 'manager'] as $who) {
        $found = $ask($this->people[$who], 'Ramadan');

        expect(array_column($found, 'href'))->toBe([route('media-requests.show', $request)]);
    }

    expect($ask($this->people['requester'], $request->reference))->toHaveCount(1)
        ->and($ask($this->people['other'], 'Ramadan'))->toBe([])
        ->and($ask($this->people['nobody'], 'Ramadan'))->toBe([]);
});

test('a notification or activity row for a request or its comment opens the request page', function () {
    $request = hubRequest(S::InProgress, 'Linked request');
    $comment = Activity::withoutRecording(fn () => MediaRequestComment::query()->create(['media_request_id' => $request->id, 'employee_id' => $this->people['requester']->employee_id, 'body' => 'Hello']));
    $links = app(SubjectLinks::class);

    expect($links->routeFor('media_request', $request->id))->toBe(route('media-requests.show', $request))
        ->and($links->routeFor('media_request_comment', $comment->id))->toBe(route('media-requests.show', $request))
        ->and($links->routeFor('media_request', 999999))->toBeNull()
        ->and(app(MediaRequestNotices::class)->link($request))->toBe(['route' => 'media-requests.show', 'parameters' => ['mediaRequest' => $request->id]]);
});

test('with the Media switch on, a Desk card row shows the request status as an hc-hr status chip', function () {
    hubRequest(S::InProgress, 'Being designed');

    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->people['requester'])->test('media-requests::desk.card', ['card' => 'media-mine'])->html())->not->toContain('hc-chip');

    config(['ui-switch.media' => true]);
    Livewire::actingAs($this->people['requester'])->test('media-requests::desk.card', ['card' => 'media-mine'])
        ->assertSee('Being designed')
        ->assertSeeHtml('hc-chip hc-chip--work');
});
