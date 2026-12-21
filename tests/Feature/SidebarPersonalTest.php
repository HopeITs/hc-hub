<?php

use App\Http\Middleware\RemembersRecentRecord;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\Task;

/**
 * A funding agreement whose proposal carries the given name: a record page the
 * sidebar's "Most used" list counts.
 */
function recentAgreement(string $proposalName = 'Agreement'): DonorProposal
{
    return DonorProposal::factory()->create(['proposal_id' => Proposal::factory()->create(['name' => $proposalName])->id]);
}

test('a person can pin a sidebar page and unpin it again', function () {
    $user = User::factory()->role('Super Admin')->create();

    $this->actingAs($user)->postJson(route('nav.pins.toggle'), ['route' => 'transfers.index'])
        ->assertOk()
        ->assertJson(['pins' => ['transfers.index']]);

    expect($user->fresh()->nav_pins)->toBe(['transfers.index']);

    $this->actingAs($user)->postJson(route('nav.pins.toggle'), ['route' => 'transfers.index'])
        ->assertOk()
        ->assertJson(['pins' => []]);

    expect($user->fresh()->nav_pins)->toBe([]);
});

test('a page the sidebar does not offer the person cannot be pinned', function () {
    $user = User::factory()->role('Team Member')->create();

    $this->actingAs($user)->postJson(route('nav.pins.toggle'), ['route' => 'admin.users.index'])
        ->assertUnprocessable();

    expect($user->fresh()->nav_pins)->toBeNull();
});

test('pinned pages show in the sidebar', function () {
    $user = User::factory()->role('Super Admin')->create(['nav_pins' => ['transfers.index', 'gone.page']]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-personal', false)
        ->assertSee('transfers.index"', false)
        ->assertDontSee('gone.page', false);
});

test('pins on pages whose sidebar group was renamed still show in the sidebar', function () {
    $pins = ['hr.leave.team', 'hr.employees.index', 'hr.recruitment.requests.index'];
    $user = User::factory()->role('Super Admin')->create(['nav_pins' => $pins]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-personal', false)
        ->assertSee('pins: '.Js::from($pins)->toHtml(), false);
});

test('opening a record counts as a use of it, kept once however often it is opened', function () {
    $user = User::factory()->role('Super Admin')->create();
    $first = recentAgreement('Gaza WASH Recovery');
    $second = recentAgreement('Shelter Winterisation');

    $this->actingAs($user)->get(route('funding-agreements.show', $first))->assertOk();
    $this->actingAs($user)->get(route('funding-agreements.show', $second))->assertOk();
    $this->actingAs($user)->get(route('funding-agreements.show', $first))->assertOk();

    expect(collect(RemembersRecentRecord::mostUsed($user->fresh()->nav_recent))->map(fn (array $entry): array => [$entry['label'], $entry['n']])->all())
        ->toBe([[$first->activityLabel(), 2], [$second->activityLabel(), 1]]);

});

test('the pinned section stays hidden until a page is pinned', function () {
    $hidden = 'data-side-personal x-show="pins.length > 0" style="display: none;"';

    $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('dashboard'))
        ->assertOk()
        ->assertSee($hidden, false);

    $this->actingAs(User::factory()->role('Super Admin')->create(['nav_pins' => ['transfers.index']]))->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-personal', false)
        ->assertDontSee($hidden, false);
});

test('the sidebar does not list the most used records', function () {
    $user = User::factory()->role('Super Admin')->create();
    $proposal = placeRow()->proposal;

    $this->actingAs($user)->get(route('proposals.show', $proposal))->assertOk();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-personal', false)
        ->assertDontSee('data-side-recent', false);
});

test('the most used list puts the record opened most often ahead of a newer one-off', function () {
    $user = User::factory()->role('Super Admin')->create();
    $regular = recentAgreement('Opened every day');
    $glance = recentAgreement('Looked at once');

    foreach (range(1, 3) as $time) {
        $this->actingAs($user)->get(route('funding-agreements.show', $regular))->assertOk();
    }
    $this->actingAs($user)->get(route('funding-agreements.show', $glance))->assertOk();

    expect(array_column(RemembersRecentRecord::mostUsed($user->fresh()->nav_recent), 'label'))->toBe([$regular->activityLabel(), $glance->activityLabel()]);
});

test('uses fade with time, so a record opened today outranks one used often long ago', function () {
    $user = User::factory()->role('Super Admin')->create();
    $old = recentAgreement('Used a lot last quarter');
    $today = recentAgreement('Opened today');

    $this->travelTo(now()->subDays(60));
    foreach (range(1, 3) as $time) {
        $this->actingAs($user)->get(route('funding-agreements.show', $old))->assertOk();
    }
    $this->travelBack();
    $this->actingAs($user)->get(route('funding-agreements.show', $today))->assertOk();

    expect(array_column(RemembersRecentRecord::mostUsed($user->fresh()->nav_recent), 'label'))->toBe([$today->activityLabel(), $old->activityLabel()]);
});

test('the sidebar shows only the few most used records but keeps counting the rest', function () {
    $user = User::factory()->role('Super Admin')->create();

    foreach (range(1, RemembersRecentRecord::Limit + 2) as $ignored) {
        $this->actingAs($user)->get(route('funding-agreements.show', recentAgreement()))->assertOk();
    }

    expect($user->fresh()->nav_recent)->toHaveCount(RemembersRecentRecord::Limit + 2)
        ->and(RemembersRecentRecord::mostUsed($user->fresh()->nav_recent))->toHaveCount(RemembersRecentRecord::Limit);
});

test('a list saved before uses were counted still reads, newest first', function () {
    $stored = [
        ['route' => 'funding-agreements.show', 'key' => 'b', 'label' => 'Newer', 'kind' => 'agreement'],
        ['route' => 'funding-agreements.show', 'key' => 'a', 'label' => 'Older', 'kind' => 'agreement'],
        'broken',
    ];

    expect(array_column(RemembersRecentRecord::mostUsed($stored), 'label'))->toBe(['Newer', 'Older']);
});

test('a record saved from a page that is no longer tracked drops off the list and frees its place', function () {
    $stored = [
        ['route' => 'retired-page.show', 'key' => 'old-place', 'label' => 'Retired place', 'kind' => 'place', 'n' => 40, 't' => now()->getTimestamp()],
        ...array_map(fn (int $index): array => ['route' => 'monthly-reports.show', 'key' => (string) $index, 'label' => 'Report '.$index, 'kind' => 'monthly_report', 'n' => 1, 't' => now()->getTimestamp() - $index], range(1, RemembersRecentRecord::Limit)),
    ];

    $labels = array_column(RemembersRecentRecord::mostUsed($stored), 'label');

    expect($labels)->not->toContain('Retired place')
        ->and($labels)->toHaveCount(RemembersRecentRecord::Limit);
});

test('inside a project the sidebar leads with that project\'s sections', function () {
    $project = placeRowFrom();

    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('projects.show', [$project, 'tab' => 'tasks']))
        ->assertOk()
        ->assertSee('data-side-context="'.$project->getRouteKey().'"', false)
        ->assertSee('data-side-section="tasks"', false)
        ->assertSee('data-side-context-back', false);

    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('projects.index'))
        ->assertDontSee('data-side-context=', false);
})->skip('Removed with the project page (spec 2026-12-09): the center page and its sidebar context are gone');

test('an area heading is marked when it holds something of the viewer\'s due within days', function () {
    $user = User::factory()->role('Super Admin')->create();
    Task::factory()->create(['created_by' => $user->id, 'due_date' => today()->addDays(2), 'department_id' => null]);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['data-side-area-heading="my-space"', 'data-side-due'], false);

    $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('dashboard'))
        ->assertDontSee('data-side-due', false);
});

test('a row\'s star comes drawn as its page stands, pinned or not', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create(['nav_pins' => ['transfers.index']]))->get(route('waiting.index'))->assertOk()->getContent();
    $star = fn (string $route): string => Str::match('/<button[^>]*data-side-pin="'.preg_quote($route, '/').'"[^>]*>/', $html);

    expect($star('transfers.index'))->toContain('aria-pressed="true"')
        ->and($star('donors.index'))->toContain('aria-pressed="false"');
});
