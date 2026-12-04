<?php

use App\Models\Activity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Exceptions\InvalidMediaRequestTransition;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaRequestReference;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
| MediaRequestWorkflow (M05): every step's legal from-statuses, guard, side
| columns, its one activity row and its one MediaRequestStepTaken event.
|
| Personas: requester (Team Member), approver (Managers, manages the
| request's program), manager (General Manager, media manager), member and
| other (Media Team).
*/

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member'),
        'approver' => userWithRole('Managers'),
        'manager' => userWithRole('General Manager'),
        'member' => userWithRole('Media Team'),
        'other' => userWithRole('Media Team'),
    ];
    $this->program = Program::factory()->create(['manager_id' => $this->people['approver']->employee_id]);
    app(MediaTeam::class)->flush();
});

function mediaWorkflow(): MediaRequestWorkflow
{
    return app(MediaRequestWorkflow::class);
}

/**
 * Swap ':person' placeholders for that persona's employee id.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function withMediaPeople(array $values): array
{
    return array_map(fn (mixed $value): mixed => is_string($value) && str_starts_with($value, ':') && isset(test()->people[substr($value, 1)])
        ? test()->people[substr($value, 1)]->employee_id
        : $value, $values);
}

/**
 * A request of the test's requester and program, in the given status.
 *
 * @param  array<string, mixed>  $attributes
 */
function mediaRequestIn(Status $status, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'status' => $status,
        'status_changed_at' => now()->subDays(2),
        ...withMediaPeople($attributes),
    ]));
}

/**
 * @return list<string>
 */
function mediaRequestActivityEvents(MediaRequest $request): array
{
    return DB::table('activities')->where('subject_id', $request->id)
        ->where('event', 'like', 'media_request.%')->pluck('event')->all();
}

test('each legal step moves the request, sets its columns, records one activity and raises one event', function (
    Status $from, array $attributes, string $actor, Closure $act, string $step, Status $to, array $expected,
) {
    Event::fake([MediaRequestStepTaken::class]);
    $request = mediaRequestIn($from, $attributes);
    $user = $this->people[$actor];

    $act(mediaWorkflow(), $request, $user, $this->people);

    $fresh = $request->fresh();
    expect($fresh->status)->toBe($to);

    foreach (withMediaPeople($expected) as $column => $value) {
        $value === ':set'
            ? expect($fresh->{$column})->not->toBeNull()
            : expect($fresh->{$column} instanceof BackedEnum ? $fresh->{$column}->value : $fresh->{$column})->toBe($value);
    }

    expect(mediaRequestActivityEvents($request))->toBe(['media_request.'.$step]);
    $properties = json_decode((string) DB::table('activities')->where('subject_id', $request->id)->where('event', 'like', 'media_request.%')->value('properties'), true);
    expect($properties['from'])->toBe($from->value)->and($properties['to'])->toBe($to->value);

    Event::assertDispatchedTimes(MediaRequestStepTaken::class, 1);
    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->step === $step
        && $event->from === $from && $event->to === $to && $event->actorEmployeeId === $user->employee_id);
})->with([
    'program approval' => [Status::ProgramApproval, [], 'approver',
        fn ($w, $r, $u) => $w->approveProgram($r, $u, 'ok'), 'program_approved', Status::MediaApproval,
        ['program_approver_id' => ':approver', 'program_approved_at' => ':set']],
    'media approval to the team' => [Status::MediaApproval, [], 'manager',
        fn ($w, $r, $u) => $w->approveMedia($r, $u, 'high'), 'media_approved', Status::ToClaim,
        ['media_approver_id' => ':manager', 'media_approved_at' => ':set', 'priority' => 'high', 'assignee_id' => null]],
    'assign' => [Status::ToClaim, [], 'manager',
        fn ($w, $r, $u, $p) => $w->assign($r, $u, $p['member']->employee_id), 'assigned', Status::Assigned,
        ['assignee_id' => ':member']],
    'claim' => [Status::ToClaim, [], 'member',
        fn ($w, $r, $u) => $w->claim($r, $u), 'claimed', Status::Assigned, ['assignee_id' => ':member']],
    'start' => [Status::Assigned, ['assignee_id' => ':member'], 'member',
        fn ($w, $r, $u) => $w->start($r, $u), 'started', Status::InProgress, []],
    'share a draft' => [Status::InProgress, ['assignee_id' => ':member'], 'member',
        fn ($w, $r, $u) => $w->shareDraft($r, $u, 'https://example.com/draft'), 'draft_shared', Status::InProgress,
        ['draft_link' => 'https://example.com/draft']],
    'first result to the internal check' => [Status::InProgress, ['assignee_id' => ':member'], 'member',
        fn ($w, $r, $u) => $w->sendResult($r, $u, 'https://example.com/v1'), 'result_sent', Status::InternalReview,
        ['result_link' => 'https://example.com/v1']],
    'later result to the requester' => [Status::InProgress, ['assignee_id' => ':member', 'internal_ok' => true], 'member',
        fn ($w, $r, $u) => $w->sendResult($r, $u, null, ['v2.pdf']), 'result_sent', Status::RequesterReview,
        ['result_link' => null]],
    'LinkedIn photos before the text check' => [Status::InProgress, ['assignee_id' => ':member', 'service' => '004', 'type' => 'post'], 'member',
        fn ($w, $r, $u) => $w->sendResult($r, $u, 'https://example.com/p'), 'result_sent', Status::TextReview, []],
    'LinkedIn photos after the text check' => [Status::InProgress, ['assignee_id' => ':member', 'service' => '004', 'type' => 'post', 'text_ok_at' => now()], 'member',
        fn ($w, $r, $u) => $w->sendResult($r, $u, 'https://example.com/p'), 'result_sent', Status::Publishing, []],
    'internal approval' => [Status::InternalReview, ['assignee_id' => ':member'], 'manager',
        fn ($w, $r, $u) => $w->approveInternal($r, $u), 'internal_approved', Status::RequesterReview, ['internal_ok' => true]],
    'internal approval delivers photos' => [Status::InternalReview, ['service' => '002', 'type' => 'event', 'result_link' => 'https://example.com/photos'], 'manager',
        fn ($w, $r, $u) => $w->approveInternal($r, $u, 'ARCHIVE_NAME'), 'delivered', Status::Delivered,
        ['archive_link' => 'https://example.com/photos', 'archive_name' => 'ARCHIVE_NAME', 'delivered_at' => ':set', 'internal_ok' => true]],
    'return to the designer' => [Status::InternalReview, [], 'manager',
        fn ($w, $r, $u) => $w->returnToDesigner($r, $u, 'Fix the logo'), 'returned_to_designer', Status::InProgress, []],
    'result approved' => [Status::RequesterReview, [], 'requester',
        fn ($w, $r, $u) => $w->approveResult($r, $u), 'result_approved', Status::Delivery, []],
    'result approved for print' => [Status::RequesterReview, ['type' => 'print'], 'approver',
        fn ($w, $r, $u) => $w->approveResult($r, $u), 'result_approved', Status::Production, []],
    'changes requested' => [Status::RequesterReview, [], 'requester',
        fn ($w, $r, $u) => $w->requestChanges($r, $u, 'Bigger title'), 'changes_requested', Status::InProgress, ['revisions' => 1]],
    'ready after production' => [Status::Production, ['assignee_id' => ':member'], 'member',
        fn ($w, $r, $u) => $w->markReady($r, $u), 'ready', Status::Delivery, []],
    'delivered' => [Status::Delivery, ['assignee_id' => ':member'], 'member',
        fn ($w, $r, $u) => $w->deliver($r, $u, 'https://example.com/archive', 'NAME'), 'delivered', Status::Delivered,
        ['archive_link' => 'https://example.com/archive', 'archive_name' => 'NAME', 'delivered_at' => ':set']],
    'pack delivered by any member' => [Status::Delivery, ['service' => '000', 'type' => 'pack'], 'member',
        fn ($w, $r, $u) => $w->deliver($r, $u), 'delivered', Status::Delivered, ['assignee_id' => ':member', 'delivered_at' => ':set', 'archive_link' => null]],
    'LinkedIn text approved' => [Status::TextReview, ['service' => '004', 'type' => 'post', 'media_approved_at' => now()], 'manager',
        fn ($w, $r, $u) => $w->approveText($r, $u, 'Final words'), 'text_approved', Status::Publishing,
        ['text_ok_by' => ':manager', 'text_ok_at' => ':set']],
    'published' => [Status::Publishing, ['service' => '004', 'type' => 'post'], 'manager',
        fn ($w, $r, $u) => $w->publish($r, $u, 'https://linkedin.com/post/1'), 'published', Status::Delivered,
        ['archive_link' => 'https://linkedin.com/post/1', 'delivered_at' => ':set']],
    'info requested' => [Status::MediaApproval, [], 'manager',
        fn ($w, $r, $u) => $w->askInfo($r, $u, 'Which size?'), 'info_requested', Status::NeedsInfo, ['return_to' => Status::MediaApproval->value]],
    'replied' => [Status::NeedsInfo, ['return_to' => Status::ToClaim], 'requester',
        fn ($w, $r, $u) => $w->reply($r, $u, 'A4'), 'replied', Status::ToClaim, ['return_to' => null]],
    'rejected' => [Status::MediaApproval, [], 'manager',
        fn ($w, $r, $u) => $w->reject($r, $u, 'Out of scope'), 'rejected', Status::Rejected, []],
    'held by the program side' => [Status::ProgramApproval, [], 'approver',
        fn ($w, $r, $u) => $w->hold($r, $u, 'Budget'), 'held', Status::OnHold,
        ['return_to' => Status::ProgramApproval->value, 'held_by' => 'program_manager']],
    'held by the media side' => [Status::InProgress, [], 'manager',
        fn ($w, $r, $u) => $w->hold($r, $u, 'Busy'), 'held', Status::OnHold,
        ['return_to' => Status::InProgress->value, 'held_by' => 'media_manager']],
    'resumed' => [Status::OnHold, ['return_to' => Status::InProgress, 'held_by' => 'media_manager'], 'manager',
        fn ($w, $r, $u) => $w->resume($r, $u), 'resumed', Status::InProgress, ['return_to' => null, 'held_by' => null]],
    'cancelled without a note' => [Status::ProgramApproval, [], 'requester',
        fn ($w, $r, $u) => $w->cancel($r, $u), 'cancelled', Status::Cancelled, []],
    'nudged' => [Status::ProgramApproval, [], 'requester',
        fn ($w, $r, $u) => $w->nudge($r, $u), 'nudged', Status::ProgramApproval, ['last_nudged_at' => ':set']],
    'edited' => [Status::MediaApproval, [], 'requester',
        fn ($w, $r, $u) => $w->update($r, $u, ['title' => 'New name']), 'edited', Status::MediaApproval, ['title' => 'New name']],
]);

test('media approval straight to a member is one step', function () {
    Event::fake([MediaRequestStepTaken::class]);
    $request = mediaRequestIn(Status::MediaApproval);
    $memberId = $this->people['member']->employee_id;

    mediaWorkflow()->approveMedia($request, $this->people['manager'], 'normal', now()->addDay()->toDateString(), $memberId);

    expect($request->fresh())->status->toBe(Status::Assigned)->assignee_id->toBe($memberId)
        ->and(mediaRequestActivityEvents($request))->toBe(['media_request.media_approved'])
        ->and(json_decode((string) DB::table('activities')->where('subject_id', $request->id)->where('event', 'like', 'media_request.%')->value('changes'), true)['assignee_id'][1])->toBe($memberId);
    Event::assertDispatchedTimes(MediaRequestStepTaken::class, 1);
    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->step === 'media_approved'
        && $event->context === ['assignee_id' => $memberId]);
});

test('the approved text keeps an edited version as finalText', function () {
    $request = mediaRequestIn(Status::InProgress, ['service' => '004', 'type' => 'post', 'media_approved_at' => now(), 'answers' => ['postText' => 'Draft']]);

    mediaWorkflow()->approveText($request, $this->people['manager'], 'Final words');

    expect($request->fresh())->status->toBe(Status::InProgress)
        ->and($request->fresh()->answer('finalText'))->toBe('Final words');
});

test('a pack delivery says so in the event', function () {
    Event::fake([MediaRequestStepTaken::class]);
    $request = mediaRequestIn(Status::Delivery, ['service' => '000', 'type' => 'pack']);

    mediaWorkflow()->deliver($request, $this->people['other']);

    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->context === ['pack' => true]);
});

test('a step from the wrong status is an invalid transition', function (Status $status, array $attributes, string $actor, Closure $act, string $step) {
    $request = mediaRequestIn($status, $attributes);

    expect(fn () => $act(mediaWorkflow(), $request, $this->people[$actor]))
        ->toThrow(fn (InvalidMediaRequestTransition $e) => expect($e->step)->toBe($step)->and($e->status)->toBe($status));
    expect($request->fresh()->status)->toBe($status)
        ->and(mediaRequestActivityEvents($request))->toBe([]);
})->with([
    'start before approval' => [Status::MediaApproval, [], 'manager', fn ($w, $r, $u) => $w->start($r, $u), 'started'],
    'deliver while in progress' => [Status::InProgress, [], 'manager', fn ($w, $r, $u) => $w->deliver($r, $u, 'https://example.com'), 'delivered'],
    'approve twice' => [Status::MediaApproval, [], 'approver', fn ($w, $r, $u) => $w->approveProgram($r, $u), 'program_approved'],
    'text check on a design' => [Status::InProgress, ['media_approved_at' => now()], 'manager', fn ($w, $r, $u) => $w->approveText($r, $u), 'text_approved'],
    'cancel at delivery' => [Status::Delivery, [], 'requester', fn ($w, $r, $u) => $w->cancel($r, $u), 'cancelled'],
    'edit once released' => [Status::ToClaim, [], 'requester', fn ($w, $r, $u) => $w->update($r, $u, ['title' => 'X']), 'edited'],
    'comment when closed' => [Status::Delivered, [], 'requester', fn ($w, $r, $u) => $w->comment($r, $u, 'hi'), 'commented'],
]);

test('a step by the wrong person is refused', function (Status $status, array $attributes, string $actor, Closure $act) {
    $request = mediaRequestIn($status, $attributes);

    expect(fn () => $act(mediaWorkflow(), $request, $this->people[$actor]))->toThrow(AuthorizationException::class);
    expect($request->fresh()->status)->toBe($status);
})->with([
    'requester approves the media side' => [Status::MediaApproval, [], 'requester', fn ($w, $r, $u) => $w->approveMedia($r, $u, 'high')],
    'member approves the program' => [Status::ProgramApproval, [], 'member', fn ($w, $r, $u) => $w->approveProgram($r, $u)],
    'another member starts' => [Status::Assigned, ['assignee_id' => ':member'], 'other', fn ($w, $r, $u) => $w->start($r, $u)],
    'member reviews the result' => [Status::RequesterReview, [], 'member', fn ($w, $r, $u) => $w->approveResult($r, $u)],
]);

test('a step that needs a note refuses a blank one', function (Status $status, string $actor, Closure $act) {
    $request = mediaRequestIn($status);

    expect(fn () => $act(mediaWorkflow(), $request, $this->people[$actor], "  \n "))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('note'));
    expect($request->fresh()->status)->toBe($status);
})->with([
    'return to designer' => [Status::InternalReview, 'manager', fn ($w, $r, $u, $n) => $w->returnToDesigner($r, $u, $n)],
    'request changes' => [Status::RequesterReview, 'requester', fn ($w, $r, $u, $n) => $w->requestChanges($r, $u, $n)],
    'ask info' => [Status::MediaApproval, 'manager', fn ($w, $r, $u, $n) => $w->askInfo($r, $u, $n)],
    'reply' => [Status::NeedsInfo, 'requester', fn ($w, $r, $u, $n) => $w->reply($r, $u, $n)],
    'reject' => [Status::MediaApproval, 'manager', fn ($w, $r, $u, $n) => $w->reject($r, $u, $n)],
    'hold' => [Status::MediaApproval, 'manager', fn ($w, $r, $u, $n) => $w->hold($r, $u, $n)],
]);

test('input the step needs is validated', function (Status $status, array $attributes, string $actor, Closure $act, string $field) {
    $request = mediaRequestIn($status, $attributes);

    expect(fn () => $act(mediaWorkflow(), $request, $this->people[$actor], $this->people))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));
    expect($request->fresh()->status)->toBe($status);
})->with([
    'a result without link or files' => [Status::InProgress, ['assignee_id' => ':member'], 'member', fn ($w, $r, $u) => $w->sendResult($r, $u, '  '), 'link'],
    'a draft with a bad link' => [Status::InProgress, ['assignee_id' => ':member'], 'member', fn ($w, $r, $u) => $w->shareDraft($r, $u, 'not a url'), 'link'],
    'delivery with a bad archive link' => [Status::Delivery, ['assignee_id' => ':member'], 'member', fn ($w, $r, $u) => $w->deliver($r, $u, 'nope'), 'archive_link'],
    'publish with a bad link' => [Status::Publishing, ['service' => '004', 'type' => 'post'], 'manager', fn ($w, $r, $u) => $w->publish($r, $u, 'nope'), 'link'],
    'an unknown priority' => [Status::MediaApproval, [], 'manager', fn ($w, $r, $u) => $w->approveMedia($r, $u, 'urgent'), 'priority'],
    'assigning someone off the team' => [Status::ToClaim, [], 'manager', fn ($w, $r, $u, $p) => $w->assign($r, $u, $p['requester']->employee_id), 'assigneeId'],
]);

test('submitting waits for the program approver unless the requester is the approver or there is none', function (string $actor, bool $withProgram, Status $status, bool $needsProgram) {
    Event::fake([MediaRequestStepTaken::class]);
    $user = $this->people[$actor];

    $request = mediaWorkflow()->submit($user, [
        'service' => '001', 'type' => 'new', 'item_code' => 'Poster', 'title' => 'Spring poster',
        'program_id' => $withProgram ? $this->program->id : null,
    ]);

    expect($request->fresh())
        ->status->toBe($status)
        ->needs_program_approval->toBe($needsProgram)
        ->requester_id->toBe($user->employee_id)
        ->reference->toBe('MR-001-'.now()->format('y').'-0001')
        ->and(mediaRequestActivityEvents($request))->toBe(['media_request.submitted']);
    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->step === 'submitted'
        && $event->from === null && $event->to === $status && $event->actorEmployeeId === $user->employee_id);
})->with([
    'someone else in the program' => ['requester', true, Status::ProgramApproval, true],
    'the program approver' => ['approver', true, Status::ToClaim, false],
    'no program' => ['requester', false, Status::MediaApproval, false],
    'a manager without a program on the request' => ['approver', false, Status::ToClaim, false],
]);

test("a manager's own request skips the media manager and reaches the team at normal priority", function () {
    $request = mediaWorkflow()->submit($this->people['approver'], [
        'service' => '001', 'type' => 'new', 'item_code' => 'Poster', 'title' => 'Spring poster', 'program_id' => $this->program->id,
    ]);

    expect($request->fresh())->status->toBe(Status::ToClaim)->priority->toBe('normal')
        ->assignee_id->toBeNull()->media_approver_id->toBeNull();
});

test("a manager filing for another manager's program waits for that manager only", function () {
    $other = userWithRole('Managers');
    Program::factory()->create(['manager_id' => $other->employee_id]);
    app(MediaTeam::class)->flush();

    $request = mediaWorkflow()->submit($other, [
        'service' => '001', 'type' => 'new', 'item_code' => 'Poster', 'title' => 'Spring poster', 'program_id' => $this->program->id,
    ]);
    expect($request->fresh())->status->toBe(Status::ProgramApproval);

    mediaWorkflow()->approveProgram($request, $this->people['approver']);

    expect($request->fresh())->status->toBe(Status::ToClaim)->priority->toBe('normal');
});

test('someone with the Managers role who manages no program still waits for the media manager', function () {
    $request = mediaWorkflow()->submit(userWithRole('Managers'), [
        'service' => '001', 'type' => 'new', 'item_code' => 'Poster', 'title' => 'Spring poster',
    ]);

    expect($request->fresh())->status->toBe(Status::MediaApproval)->priority->toBeNull();
});

test('a pack request goes straight to delivery', function () {
    Event::fake([MediaRequestStepTaken::class]);

    $request = mediaWorkflow()->requestPack($this->people['requester'], ['title' => 'Logo pack', 'pack_files' => ['logos/hc.zip']]);

    expect($request->fresh())->status->toBe(Status::Delivery)->service->toBe('000')->item_code->toBe('HCPACK')
        ->needs_program_approval->toBeFalse()->pack_files->toBe(['logos/hc.zip'])
        ->and(mediaRequestActivityEvents($request))->toBe(['media_request.pack_requested']);
    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->step === 'pack_requested');
});

test('changing the program while waiting for approval resets the program approval', function () {
    $request = mediaRequestIn(Status::MediaApproval, ['needs_program_approval' => false, 'program_id' => null, 'program_approver_id' => ':approver', 'program_approved_at' => now()]);

    mediaWorkflow()->update($request, $this->people['requester'], ['program_id' => $this->program->id]);

    expect($request->fresh())->status->toBe(Status::ProgramApproval)->needs_program_approval->toBeTrue()
        ->program_approver_id->toBeNull()->program_approved_at->toBeNull();
});

test('an edit that changes nothing records nothing', function () {
    Event::fake([MediaRequestStepTaken::class]);
    $request = mediaRequestIn(Status::MediaApproval, ['title' => 'Same']);

    mediaWorkflow()->update($request, $this->people['requester'], ['title' => 'Same']);

    expect(mediaRequestActivityEvents($request))->toBe([]);
    Event::assertNotDispatched(MediaRequestStepTaken::class);
});

test('a comment is stored and recorded without moving the request', function () {
    Event::fake([MediaRequestStepTaken::class]);
    $request = mediaRequestIn(Status::InProgress);

    $comment = mediaWorkflow()->comment($request, $this->people['requester'], '  Looks good  ');

    expect($comment->body)->toBe('Looks good')
        ->and($comment->employee_id)->toBe($this->people['requester']->employee_id)
        ->and(mediaRequestActivityEvents($request))->toBe(['media_request.commented']);
    Event::assertDispatched(MediaRequestStepTaken::class, fn (MediaRequestStepTaken $event): bool => $event->step === 'commented'
        && $event->from === Status::InProgress && $event->to === Status::InProgress && $event->context === ['comment_id' => $comment->id]);

    expect(fn () => mediaWorkflow()->comment($request, $this->people['requester'], '   '))->toThrow(ValidationException::class)
        ->and(fn () => mediaWorkflow()->comment($request, $this->people['requester'], str_repeat('a', 2001)))->toThrow(ValidationException::class);
});

test('references count up per service and year, deleted ones included', function () {
    $this->travelTo(Carbon::create(2026, 5, 1));
    Activity::withoutRecording(function (): void {
        MediaRequest::factory()->create(['reference' => 'MR-001-26-0007'])->delete();
        MediaRequest::factory()->create(['reference' => 'MR-002-26-0030']);
        MediaRequest::factory()->create(['reference' => 'MR-001-25-0090']);
    });

    expect(MediaRequestReference::next('001'))->toBe('MR-001-26-0008')
        ->and(MediaRequestReference::next('003'))->toBe('MR-003-26-0001')
        ->and(MediaRequestReference::next('001', Carbon::create(2025, 3, 1)))->toBe('MR-001-25-0091');
});

test('filing retries when another request took the reference first', function () {
    $tries = 0;
    $racing = false;
    MediaRequest::creating(function (MediaRequest $request) use (&$tries, &$racing): void {
        if ($racing) {
            return;
        }
        $tries++;
        if ($tries === 1) {
            $racing = true;
            MediaRequest::factory()->create(['reference' => $request->reference]);
            $racing = false;
        }
    });

    $request = mediaWorkflow()->requestPack($this->people['requester'], ['title' => 'Pack', 'pack_files' => ['a.zip']]);

    expect($tries)->toBe(2)->and($request->exists)->toBeTrue();
});

test('filing gives up after three clashing references', function () {
    $tries = 0;
    $racing = false;
    MediaRequest::creating(function (MediaRequest $request) use (&$tries, &$racing): void {
        if ($racing) {
            return;
        }
        $tries++;
        $racing = true;
        MediaRequest::factory()->create(['reference' => $request->reference]);
        $racing = false;
    });

    expect(fn () => mediaWorkflow()->requestPack($this->people['requester'], ['title' => 'Pack', 'pack_files' => ['a.zip']]))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and($tries)->toBe(3)
        ->and(MediaRequest::withTrashed()->count())->toBe(0);
});
