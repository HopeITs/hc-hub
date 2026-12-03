<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Policies\MediaRequestPolicy;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The media request policy (M05-A): one ability per workflow step, answered
| from media-requests.* permissions and MediaTeam, per status and persona.
*/

/**
 * One account per persona plus a request of the given shape: the requester
 * filed it, the approver manages its program, `member` is its assignee,
 * `other` is a second team member, `manager` is the General Manager.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{request: MediaRequest, users: array<string, User>}
 */
function mediaScenario(array $attributes = []): array
{
    $users = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'approver' => userWithRole('Managers', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'other' => userWithRole('Media Team', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'outsider' => userWithRole('Team Member', insertHrEmployee()),
    ];
    $program = Program::factory()->create(['manager_id' => $users['approver']->employee_id]);

    $request = Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => $users['requester']->employee_id,
        'program_id' => $program->id,
        'assignee_id' => $users['member']->employee_id,
        'status_changed_at' => now()->subDays(2),
        ...$attributes,
    ]));

    app(MediaTeam::class)->flush();

    return ['request' => $request, 'users' => $users];
}

/**
 * The personas the ability allows for the request.
 *
 * @return list<string>
 */
function mediaAllowed(string $ability, array $scenario): array
{
    return collect($scenario['users'])
        ->filter(fn (User $user): bool => Gate::forUser($user)->allows($ability, $scenario['request']))
        ->keys()
        ->all();
}

const ALL_BUT_OUTSIDER = ['requester', 'approver', 'member', 'other', 'manager'];

dataset('abilities by status', [
    // view and comment
    'view: any status' => ['view', S::InProgress, ALL_BUT_OUTSIDER],
    'view: closed' => ['view', S::Delivered, ALL_BUT_OUTSIDER],
    'comment: open' => ['comment', S::InProgress, ALL_BUT_OUTSIDER],
    'comment: closed' => ['comment', S::Delivered, []],
    'attach: open' => ['attach', S::InProgress, ['requester', 'member', 'other', 'manager']],
    'attach: closed' => ['attach', S::Rejected, []],
    // requester edits
    'update: program approval' => ['update', S::ProgramApproval, ['requester']],
    'update: needs info' => ['update', S::NeedsInfo, ['requester']],
    'update: in progress' => ['update', S::InProgress, []],
    // approvals
    'approveProgram: right status' => ['approveProgram', S::ProgramApproval, ['approver', 'manager']],
    'approveProgram: wrong status' => ['approveProgram', S::MediaApproval, []],
    'approveMedia: right status' => ['approveMedia', S::MediaApproval, ['manager']],
    'approveMedia: wrong status' => ['approveMedia', S::ProgramApproval, []],
    // claiming and assigning
    'assign: to claim' => ['assign', S::ToClaim, ['manager']],
    'assign: in progress' => ['assign', S::InProgress, ['manager']],
    'assign: production' => ['assign', S::Production, []],
    'claim: to claim' => ['claim', S::ToClaim, ['member', 'other']],
    'claim: assigned' => ['claim', S::Assigned, []],
    // the work
    'start: assigned' => ['start', S::Assigned, ['member', 'manager']],
    'start: in progress' => ['start', S::InProgress, []],
    'work: in progress' => ['work', S::InProgress, ['member', 'manager']],
    'work: assigned' => ['work', S::Assigned, []],
    'reviewInternal: right status' => ['reviewInternal', S::InternalReview, ['manager']],
    'reviewInternal: wrong status' => ['reviewInternal', S::InProgress, []],
    'reviewResult: right status' => ['reviewResult', S::RequesterReview, ['requester', 'approver', 'manager']],
    'reviewResult: wrong status' => ['reviewResult', S::InternalReview, []],
    'markReady: production' => ['markReady', S::Production, ['member', 'manager']],
    'markReady: delivery' => ['markReady', S::Delivery, []],
    'deliver: delivery' => ['deliver', S::Delivery, ['member', 'manager']],
    'deliver: production' => ['deliver', S::Production, []],
    'publish: publishing' => ['publish', S::Publishing, ['manager']],
    'publish: delivery' => ['publish', S::Delivery, []],
    // questions
    'askInfo: program approval' => ['askInfo', S::ProgramApproval, ['approver', 'manager']],
    'askInfo: media approval' => ['askInfo', S::MediaApproval, ['manager']],
    'askInfo: to claim' => ['askInfo', S::ToClaim, ['manager']],
    'askInfo: assigned' => ['askInfo', S::Assigned, ['member', 'manager']],
    'askInfo: in progress' => ['askInfo', S::InProgress, ['member', 'manager']],
    'askInfo: requester review' => ['askInfo', S::RequesterReview, []],
    'reply: needs info' => ['reply', S::NeedsInfo, ['requester']],
    'reply: in progress' => ['reply', S::InProgress, []],
    // stopping
    'reject: program approval' => ['reject', S::ProgramApproval, ['approver', 'manager']],
    'reject: media approval' => ['reject', S::MediaApproval, ['manager']],
    'reject: in progress' => ['reject', S::InProgress, []],
    'hold: program approval' => ['hold', S::ProgramApproval, ['approver', 'manager']],
    'hold: in progress' => ['hold', S::InProgress, ['manager']],
    'hold: on hold' => ['hold', S::OnHold, []],
    'hold: needs info' => ['hold', S::NeedsInfo, []],
    'hold: closed' => ['hold', S::Cancelled, []],
    'resume: not on hold' => ['resume', S::InProgress, []],
    'cancel: open' => ['cancel', S::InProgress, ['requester', 'manager']],
    'cancel: delivery' => ['cancel', S::Delivery, []],
    'cancel: closed' => ['cancel', S::Delivered, []],
    // nudging: never the one who holds the request
    'nudge: program approval' => ['nudge', S::ProgramApproval, ['requester']],
    'nudge: media approval' => ['nudge', S::MediaApproval, ['requester', 'approver']],
    'nudge: in progress' => ['nudge', S::InProgress, ['requester', 'approver']],
    'nudge: text review' => ['nudge', S::TextReview, ['requester', 'approver']],
    'nudge: publishing' => ['nudge', S::Publishing, ['requester', 'approver']],
    'nudge: needs info' => ['nudge', S::NeedsInfo, ['approver', 'manager']],
    'nudge: closed' => ['nudge', S::Delivered, []],
    // housekeeping
    'delete' => ['delete', S::Delivered, ['manager']],
    'restore' => ['restore', S::Delivered, ['manager']],
]);

it('answers each ability per status and persona', function (string $ability, S $status, array $allowed) {
    $scenario = mediaScenario(['status' => $status]);

    expect(mediaAllowed($ability, $scenario))->toEqualCanonicalizing($allowed);
})->with('abilities by status');

it('lets only the side that paused a request resume it', function (string $heldBy, array $allowed) {
    $scenario = mediaScenario(['status' => S::OnHold, 'held_by' => $heldBy]);

    expect(mediaAllowed('resume', $scenario))->toEqualCanonicalizing($allowed);
})->with([
    'program side' => ['program_manager', ['approver', 'manager']],
    'media side' => ['media_manager', ['manager']],
]);

it('nudges the holder of a held request, not the holder themself', function () {
    $scenario = mediaScenario(['status' => S::OnHold, 'held_by' => 'program_manager']);

    expect(mediaAllowed('nudge', $scenario))->toEqualCanonicalizing(['requester']);
});

it('holds a nudge back while the request is fresh or was nudged lately', function (array $attributes) {
    $scenario = mediaScenario(['status' => S::MediaApproval, ...$attributes]);

    expect(mediaAllowed('nudge', $scenario))->toBe([]);
})->with([
    'changed an hour ago' => [['status_changed_at' => now()->subHour()]],
    'nudged an hour ago' => [['last_nudged_at' => now()->subHour()]],
]);

it('nudges a request whose status never changed', function () {
    $scenario = mediaScenario(['status' => S::MediaApproval, 'status_changed_at' => null]);

    expect(mediaAllowed('nudge', $scenario))->toEqualCanonicalizing(['requester', 'approver']);
});

it('keeps a pack out of requester edits and lets any team member hand it over', function () {
    $pack = mediaScenario(['service' => '000', 'status' => S::ProgramApproval]);
    $delivery = mediaScenario(['service' => '000', 'status' => S::Delivery]);

    expect(mediaAllowed('update', $pack))->toBe([])
        ->and(mediaAllowed('deliver', $delivery))->toEqualCanonicalizing(['member', 'other', 'manager']);
});

it('opens the LinkedIn text check once, after media approval', function (array $attributes, array $allowed) {
    $scenario = mediaScenario(['service' => '004', 'status' => S::InProgress, ...$attributes]);

    expect(mediaAllowed('reviewText', $scenario))->toEqualCanonicalizing($allowed);
})->with([
    'approved, text open' => [['media_approved_at' => now()], ['manager']],
    'text already cleared' => [['media_approved_at' => now(), 'text_ok_at' => now()], []],
    'not approved yet' => [[], []],
    'other service' => [['service' => '001', 'media_approved_at' => now()], []],
    'status past the check' => [['status' => S::Delivery, 'media_approved_at' => now()], []],
]);

it('lets the requester see only their own request', function () {
    $scenario = mediaScenario(['status' => S::MediaApproval]);
    $someoneElse = userWithRole('Team Member', insertHrEmployee());
    $otherProgramApprover = userWithRole('Managers', insertHrEmployee());
    Program::factory()->create(['manager_id' => $otherProgramApprover->employee_id]);

    expect(Gate::forUser($someoneElse)->allows('view', $scenario['request']))->toBeFalse()
        ->and(Gate::forUser($otherProgramApprover)->allows('view', $scenario['request']))->toBeFalse();
});

it('gates the list, creation, log and export by permission', function () {
    $requester = userWithRole('Team Member', insertHrEmployee());
    $withoutEmployee = userWithRole('Team Member');
    $withoutEmployee->forceFill(['employee_id' => null])->save();
    $manager = userWithRole('General Manager', insertHrEmployee());

    expect(Gate::forUser($requester)->allows('viewAny', MediaRequest::class))->toBeTrue()
        ->and(Gate::forUser($requester)->allows('create', MediaRequest::class))->toBeTrue()
        ->and(Gate::forUser($withoutEmployee->refresh())->allows('create', MediaRequest::class))->toBeFalse()
        ->and(Gate::forUser($requester)->allows('viewLog', MediaRequest::class))->toBeFalse()
        ->and(Gate::forUser($requester)->allows('export', MediaRequest::class))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('viewLog', MediaRequest::class))->toBeTrue()
        ->and(Gate::forUser($manager)->allows('export', MediaRequest::class))->toBeTrue();
});

it('is found by Laravel for the model', function () {
    expect(Gate::getPolicyFor(MediaRequest::class))->toBeInstanceOf(MediaRequestPolicy::class);
});
