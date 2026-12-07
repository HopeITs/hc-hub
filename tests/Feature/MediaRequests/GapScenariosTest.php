<?php

use App\Models\Activity;
use App\Notifications\AppNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Console\MediaRequestsSchedule;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
| UAT gap scenarios (6.2): MR-06 on behalf, MR-07/08/12 the reason the
| requester reads after a side path, MR-17 the log, MR-23 the schedule.
*/

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'other' => userWithRole('Team Member', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
    ];
    $this->program = Program::factory()->create();
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function gapRequest(S $status, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'status' => $status,
        'status_changed_at' => now()->subDay(),
        ...$attributes,
    ]));
}

test('MR-06: a request filed for another person is in their list and they are told', function () {
    Notification::fake();

    $filer = $this->people['member'];
    $other = $this->people['other'];

    $request = app(MediaRequestWorkflow::class)->submit($filer, [
        'service' => '001',
        'type' => 'new',
        'item_code' => 'SocialMedia',
        'title' => 'Filed For Them',
        'answers' => ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']],
        'program_id' => $this->program->id,
        'city_id' => insertHrCity(),
        'needed_by' => now()->addWeeks(3)->toDateString(),
        'requester_id' => $other->employee_id,
    ]);

    expect($request->requester_id)->toBe($other->employee_id);

    Notification::assertSentTo($other, AppNotification::class);

    Livewire::actingAs($other)->test('media-requests::requests.index')->assertSee('Filed For Them');
});

test('MR-07: a rejection closes the request', function () {
    $request = gapRequest(S::MediaApproval);

    Livewire::actingAs($this->people['manager'])->test('media-requests::requests.show', ['mediaRequest' => $request])
        ->call('act', 'reject')->set('note', 'Out of scope for this quarter')->call('takeStep');

    expect($request->fresh()->status)->toBe(S::Rejected);
});

test('MR-08: an information request holds the request and the answer returns the request to the step it left', function () {
    $request = gapRequest(S::MediaApproval);

    Livewire::actingAs($this->people['manager'])->test('media-requests::requests.show', ['mediaRequest' => $request])
        ->call('act', 'askInfo')->set('note', 'Which date is firm?')->call('takeStep');

    expect($request->fresh()->status)->toBe(S::NeedsInfo);

    Livewire::actingAs($this->people['requester'])->test('media-requests::requests.show', ['mediaRequest' => $request->fresh()])
        ->call('act', 'reply')->set('note', 'The 20th')->call('takeStep');

    expect($request->fresh()->status)->toBe(S::MediaApproval);
});

test('MR-12: asking for changes at review sends the work back to the team', function () {
    $request = gapRequest(S::RequesterReview, ['assignee_id' => $this->people['member']->employee_id]);

    Livewire::actingAs($this->people['requester'])->test('media-requests::requests.show', ['mediaRequest' => $request])
        ->call('act', 'requestChanges')->set('note', 'Make the logo bigger')->call('takeStep');

    expect($request->fresh()->status)->toBe(S::InProgress);
});

test('MR-17: the log is open to the media manager and closed to a media team member', function () {
    $this->actingAs($this->people['manager'])->get(route('activity.index'))->assertOk();
    $this->actingAs($this->people['member'])->get(route('activity.index'))->assertForbidden();
});

test('MR-23: the deadline reminder and the review alert are scheduled', function () {
    $schedule = new Schedule;
    (new MediaRequestsSchedule)->schedule($schedule);

    $commands = collect($schedule->events())->map(fn ($event): string => (string) $event->command);

    expect($commands->contains(fn (string $c): bool => str_contains($c, 'media-requests:remind')))->toBeTrue()
        ->and($commands->contains(fn (string $c): bool => str_contains($c, 'media-requests:review-alert')))->toBeTrue();
});

/*
| DEFECT: the note of a side-path step is kept only on the activity row; the
| request page shows no reason, question or change request to the requester.
*/
test('MR-07/08/12: the requester reads the reason on the request page', function (S $from, string $who, string $step, string $note) {
    $request = gapRequest($from, ['assignee_id' => $this->people['member']->employee_id]);

    Livewire::actingAs($this->people[$who])->test('media-requests::requests.show', ['mediaRequest' => $request])
        ->call('act', $step)->set('note', $note)->call('takeStep');

    $this->actingAs($this->people['requester'])->get(route('media-requests.show', $request))->assertSee($note);
})->with([
    'rejection' => [S::MediaApproval, 'manager', 'reject', 'Out of scope for this quarter'],
    'info request' => [S::MediaApproval, 'manager', 'askInfo', 'Which date is firm?'],
    'changes request' => [S::RequesterReview, 'requester', 'requestChanges', 'Make the logo bigger'],
])->todo();
