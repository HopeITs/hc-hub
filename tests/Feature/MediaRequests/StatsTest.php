<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaRequestStats;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The statistics page (M10): who may open it, and the numbers on a small
| known set of requests, in the period and for all time.
*/

const STATS = 'media-requests::reports.stats';

beforeEach(function () {
    $this->people = [
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'ann' => userWithRole('Media Team', insertHrEmployee()),
        'bob' => userWithRole('Media Team', insertHrEmployee()),
        'requester' => userWithRole('Team Member', insertHrEmployee()),
    ];
    app(MediaTeam::class)->flush();
});

/**
 * Seven requests received now (four delivered, three open) and one rejected a
 * hundred days ago. Ann delivered an early and a late one and is working on a
 * third; Bob delivered an on-time one and one imported from the old sheet.
 */
function statsDataset(): void
{
    $ann = test()->people['ann']->employee_id;
    $bob = test()->people['bob']->employee_id;
    $noon = now()->startOfDay()->addHours(12);

    Activity::withoutRecording(function () use ($ann, $bob, $noon): void {
        $delivered = fn (int $assignee, string $neededBy, array $more = []) => MediaRequest::factory()->delivered()->create([
            'assignee_id' => $assignee, 'delivered_at' => $noon, 'needed_by' => $neededBy, ...$more,
        ]);

        $early = $delivered($ann, $noon->copy()->addDays(2)->toDateString());
        $delivered($ann, $noon->copy()->subDays(3)->toDateString());
        $delivered($bob, $noon->toDateString());
        $delivered($bob, $noon->toDateString(), ['imported_from' => 'sheet']);

        MediaRequest::factory()->inProgress()->create(['assignee_id' => $ann]);
        MediaRequest::factory()->create(['status' => S::ToClaim]);
        MediaRequest::factory()->awaitingApproval()->create(['type' => 'edit']);
        MediaRequest::factory()->create(['status' => S::Rejected, 'created_at' => now()->subDays(100)]);

        Activity::query()->create([
            'actor_id' => null, 'subject_type' => $early->getMorphClass(), 'subject_id' => $early->id,
            'module' => 'media-requests', 'event' => 'media_request.changes_requested', 'changes' => [], 'properties' => [],
        ]);
    });
}

test('the team and the media manager open the page, the requester does not', function (string $who, bool $allowed) {
    $response = $this->actingAs($this->people[$who])->get(route('media-requests.stats'));

    $allowed ? $response->assertOk() : $response->assertForbidden();
})->with([
    'manager' => ['manager', true],
    'team member' => ['ann', true],
    'requester' => ['requester', false],
]);

test('it counts the period, the team and how deliveries went', function () {
    statsDataset();

    $s = app(MediaRequestStats::class)->for(30);

    expect($s['team'])->toBe(['members' => 2, 'working' => 1, 'holding' => 1])
        ->and($s['requests'])->toMatchArray(['created' => 7, 'open' => 3, 'toClaim' => 1, 'waitingApproval' => 1, 'delivered' => 4, 'rejected' => 0])
        ->and($s['timing'])->toBe(['early' => 1, 'onTime' => 1, 'late' => 1, 'unknown' => 1])
        ->and($s['returned'])->toBe(1)
        ->and($s['avgDays'])->toBe(1.0)
        ->and($s['byService'])->toBe([['key' => '001', 'count' => 7]])
        ->and(collect($s['byType'])->pluck('count', 'key')->all())->toBe(['001.new' => 6, '001.edit' => 1]);
});

test('each person has their own delivered, on-time, working and returned counts', function () {
    statsDataset();

    $people = collect(app(MediaRequestStats::class)->for(30)['people'])->keyBy(fn (array $p): int => $p['user']->employee_id);
    $ann = $people[$this->people['ann']->employee_id];
    $bob = $people[$this->people['bob']->employee_id];

    expect($ann)->toMatchArray(['delivered' => 2, 'timed' => 2, 'onTime' => 1, 'early' => 1, 'working' => 1, 'holding' => 1, 'returned' => 1])
        ->and($bob)->toMatchArray(['delivered' => 2, 'timed' => 1, 'onTime' => 1, 'early' => 0, 'working' => 0, 'holding' => 0, 'returned' => 0]);
});

test('all time also counts what came in before the period', function () {
    statsDataset();

    $s = app(MediaRequestStats::class)->for(null);

    expect($s['requests'])->toMatchArray(['created' => 8, 'rejected' => 1]);
});

test('the page shows the figures and ignores an unknown period', function () {
    statsDataset();

    Livewire::actingAs($this->people['manager'])->test(STATS)
        ->set('days', 7)
        ->assertSeeHtml('data-metric="created"')
        ->assertSeeInOrder([__('media_requests_reports.stats.created'), '7'])
        ->assertSee($this->people['ann']->name)
        ->assertSet('days', 7)
        ->assertSee(trans_choice('media_requests_reports.stats.last_days', 30, ['n' => 30]));
});
