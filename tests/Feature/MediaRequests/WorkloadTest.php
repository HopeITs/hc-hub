<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| Workload (M14-2b): approving pre-selects the least busy person who qualifies,
| and the assign list shows what each person already has in hand.
*/

const WORKLOAD_SHOW = 'media-requests::requests.show';

beforeEach(function () {
    $this->cities = collect(['ALP', 'LAT'])
        ->mapWithKeys(fn (string $slug): array => [$slug => City::factory()->create(['slug' => $slug, 'name_en' => $slug])]);
    $this->manager = userWithRole('General Manager', insertHrEmployee());
    $this->requester = userWithRole('Team Member', insertHrEmployee());
    $approver = userWithRole('Managers', insertHrEmployee());
    $this->program = Program::factory()->create(['manager_id' => $approver->employee_id]);
    app(MediaTeam::class)->flush();
});

function workloadMember(string $slug): User
{
    return userWithRole('Media Team', insertHrEmployee(test()->cities[$slug]->id, $slug));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function workloadRequest(string $slug, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->requester->employee_id,
        'program_id' => test()->program->id,
        'service' => '002',
        'type' => 'shoot',
        'city_id' => test()->cities[$slug]->id,
        'status' => S::MediaApproval,
        'status_changed_at' => now(),
        ...$attributes,
    ]));
}

function giveWork(User $member, int $count, S $status = S::InProgress): void
{
    foreach (range(1, $count) as $ignored) {
        workloadRequest('ALP', ['status' => $status, 'assignee_id' => $member->employee_id]);
    }
}

test('approving suggests the least busy member of the covering team', function () {
    $first = workloadMember('ALP');
    $second = workloadMember('ALP');
    giveWork($first, 2);
    giveWork($second, 1);
    $request = workloadRequest('ALP');
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(WORKLOAD_SHOW, ['mediaRequest' => $request])
        ->call('act', 'approveMedia')
        ->assertSet('assigneeId', (string) $second->employee_id);
});

test('a tie goes to the first of the team order, and only open work counts', function () {
    $members = collect([workloadMember('ALP'), workloadMember('ALP')])->sortBy('name')->values();
    giveWork($members[1], 1, S::Delivered);
    giveWork($members[0], 1, S::OnHold);
    $request = workloadRequest('ALP');
    app(MediaTeam::class)->flush();

    expect(app(MediaTeam::class)->openLoad())->toBe([])
        ->and(app(MediaTeam::class)->suggestedAssignee($request)?->id)->toBe($members[0]->id);
});

test('a busy member of the covering team is still preferred over an idle one from elsewhere', function () {
    $aleppo = workloadMember('ALP');
    workloadMember('LAT');
    giveWork($aleppo, 3);
    $request = workloadRequest('ALP');
    app(MediaTeam::class)->flush();

    expect(app(MediaTeam::class)->suggestedAssignee($request)?->id)->toBe($aleppo->id);
});

test('the assign list shows what each member has in hand', function () {
    $busy = workloadMember('ALP');
    $idle = workloadMember('ALP');
    giveWork($busy, 2);
    $request = workloadRequest('ALP', ['status' => S::ToClaim]);
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(WORKLOAD_SHOW, ['mediaRequest' => $request])
        ->call('act', 'assign')
        ->assertSee($busy->name.' · ALP · 2 in hand', false)
        ->assertSee($idle->name.' · ALP · nothing in hand', false);
});
