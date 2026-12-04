<?php

use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\Tracking\Models\Risk;

/*
| A media manager has no activity-log.view, but media-requests.view-log
| opens the hub's activity log to the media rows only (ActivityScope).
*/

beforeEach(function () {
    $this->riskAuthor = userWithRole('Managers');
    $this->mediaAuthor = userWithRole('Team Member');

    $this->actingAs($this->riskAuthor);
    Risk::factory()->create(['name' => 'Road closure']);

    $this->actingAs($this->mediaAuthor);
    MediaRequest::factory()->create(['title' => 'Eid poster']);
});

test('the log opens to full readers and to media managers, and refuses everyone else', function (string $role, int $status) {
    $this->actingAs(userWithRole($role))->get(route('activity.index'))->assertStatus($status);
})->with([
    ['Super Admin', 200],
    ['General Manager', 200],
    ['Media Manager', 200],
    ['Media Team', 403],
    ['Managers', 403],
]);

test('the sidebar links the log for the media manager but not the media team', function () {
    $routes = fn (User $user): array => collect(app(Destinations::class)->sidebarFor($user))
        ->flatMap(fn (array $group): array => array_column($group['items'], 'route'))
        ->all();

    expect($routes(userWithRole('Media Manager')))->toContain('activity.index')
        ->and($routes(userWithRole('Media Team')))->not->toContain('activity.index');
});

test('a full reader still sees every area, media requests among them', function () {
    $page = Livewire::actingAs(userWithRole('General Manager'))->test('pages::activity.index')
        ->assertSeeText('Road closure')
        ->assertSeeText('Eid poster')
        ->assertSeeHtml('data-activity-report-toggle');

    expect($page->instance()->areaOptions)->toContain('risks', 'media-requests')
        ->and($page->instance()->actorOptions->pluck('id')->all())->toContain($this->riskAuthor->id, $this->mediaAuthor->id);

    $page->set('module', 'media-requests')->assertSeeText('Eid poster')->assertDontSeeText('Road closure');
});

test('a media manager sees only media rows: list, counts, people and areas', function () {
    $page = Livewire::actingAs(userWithRole('Media Manager'))->test('pages::activity.index')
        ->assertSeeText('Eid poster')
        ->assertDontSeeText('Road closure')
        ->assertDontSeeHtml('data-activity-report-toggle')
        ->assertDontSeeHtml('data-activity-hr-archive');

    expect($page->instance()->summary)->toBe(['today' => 1, 'week' => 1])
        ->and($page->instance()->activities->total())->toBe(1)
        ->and($page->instance()->areaOptions)->toBe(['media-requests'])
        ->and($page->instance()->actorOptions->pluck('id')->all())->toBe([$this->mediaAuthor->id]);

    $page->set('actor', (string) $this->riskAuthor->id)->assertDontSeeText('Road closure');
});

test('another area in the address shows a media manager nothing from it', function () {
    $page = Livewire::withQueryParams(['module' => 'risks'])
        ->actingAs(userWithRole('Media Manager'))
        ->test('pages::activity.index')
        ->assertDontSeeText('Road closure');

    expect($page->instance()->activities->total())->toBe(0)
        ->and($page->instance()->summary)->toBe(['today' => 0, 'week' => 0]);
});

test('the activity card on the Desk reads the same areas as the page', function () {
    $card = app(PageCards::class)->for('activity.index');
    $mediaManager = userWithRole('Media Manager');
    $titles = fn (User $user): string => $card->rows($user)->pluck('title')->implode(' | ');

    expect($titles($mediaManager))->toContain('Eid poster')->not->toContain('Road closure')
        ->and($card->figures($mediaManager)[0]['value'] ?? null)->toBe('1')
        ->and($titles(userWithRole('General Manager')))->toContain('Eid poster', 'Road closure');
});

test('the hub-wide usage report and its files are refused to a media manager', function (string $action) {
    Livewire::actingAs(userWithRole('Media Manager'))->test('pages::activity.index')
        ->call($action)
        ->assertForbidden();
})->with(['toggleReport', 'exportReport', 'exportReportXlsx']);
