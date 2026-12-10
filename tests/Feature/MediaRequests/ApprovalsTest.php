<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| Waiting on you (M09): every request the viewer may act on now, in the group
| of the step they take, and only where the policy ability allows it.
*/

const APPROVALS = 'media-requests::requests.approvals';

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'approver' => userWithRole('Managers', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'outsider' => userWithRole('Team Member', insertHrEmployee()),
    ];
    $this->program = Program::factory()->create(['manager_id' => $this->people['approver']->employee_id]);
    $this->otherProgram = Program::factory()->create();
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function waitingRequest(S $status, string $title, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'title' => $title,
        'status' => $status,
        'status_changed_at' => now()->subDays(2),
        ...$attributes,
    ]));
}

test('the program approver sees the requests waiting for their program, not other programs', function () {
    waitingRequest(S::ProgramApproval, 'For My Program');
    waitingRequest(S::ProgramApproval, 'For Another Program', ['program_id' => $this->otherProgram->id]);
    waitingRequest(S::MediaApproval, 'Media Side Only');

    Livewire::actingAs($this->people['approver'])->test(APPROVALS)
        ->assertSee(__('media_requests_lists.approvals.groups.program'))
        ->assertSee('For My Program')
        ->assertDontSee('For Another Program')
        ->assertDontSee('Media Side Only')
        ->assertDontSee(__('media_requests_lists.approvals.groups.media'));
});

test('the media manager sees approvals, checks and held requests, each in its group', function () {
    waitingRequest(S::MediaApproval, 'Needs Approval');
    waitingRequest(S::InternalReview, 'Needs Check');
    waitingRequest(S::OnHold, 'Held By Media', ['held_by' => 'media_manager', 'return_to' => S::InProgress]);
    waitingRequest(S::OnHold, 'Held By Program', ['held_by' => 'program_manager', 'return_to' => S::ProgramApproval]);
    waitingRequest(S::InProgress, 'Being Worked');

    $component = Livewire::actingAs($this->people['manager'])->test(APPROVALS)
        ->assertSee('Needs Approval')->assertSee('Needs Check')->assertSee('Held By Media')
        ->assertSee('Held By Program')->assertDontSee('Being Worked');

    expect(array_keys($component->instance()->groups))->toBe(['media', 'check', 'resume']);
});

test('the requester sees what waits for their answer or their review', function () {
    waitingRequest(S::RequesterReview, 'Result To Review');
    waitingRequest(S::NeedsInfo, 'Question For You', ['return_to' => S::MediaApproval]);
    waitingRequest(S::MediaApproval, 'Just Sent');
    waitingRequest(S::RequesterReview, 'Not Mine To Review', ['requester_id' => $this->people['outsider']->employee_id, 'program_id' => $this->otherProgram->id]);

    $component = Livewire::actingAs($this->people['requester'])->test(APPROVALS)
        ->assertSee('Result To Review')->assertSee('Question For You')
        ->assertDontSee('Just Sent')->assertDontSee('Not Mine To Review');

    expect(array_keys($component->instance()->groups))->toBe(['review', 'reply']);
});

test('every listed request is one the viewer may act on, and an empty list says so', function () {
    $requests = [
        waitingRequest(S::ProgramApproval, 'P'),
        waitingRequest(S::MediaApproval, 'M'),
        waitingRequest(S::InternalReview, 'I'),
        waitingRequest(S::RequesterReview, 'R'),
        waitingRequest(S::NeedsInfo, 'N', ['return_to' => S::MediaApproval]),
    ];

    foreach (['approver', 'manager', 'requester', 'member', 'outsider'] as $who) {
        $listed = collect(Livewire::actingAs($this->people[$who])->test(APPROVALS)->instance()->groups)->flatten()->pluck('id')->all();
        $mayAct = collect($requests)->filter(fn (MediaRequest $request): bool => collect(['approveProgram', 'approveMedia', 'reviewInternal', 'reviewResult', 'reply'])
            ->contains(fn (string $ability): bool => $this->people[$who]->can($ability, $request)))->pluck('id')->all();

        expect($listed)->toEqualCanonicalizing($mayAct, $who);
    }

    Livewire::actingAs($this->people['member'])->test(APPROVALS)->assertSee(__('media_requests_lists.approvals.empty.heading'));
});

test('a row opens the request page', function () {
    $request = waitingRequest(S::MediaApproval, 'Open Me');

    $this->actingAs($this->people['manager'])->get(route('media-requests.approvals'))
        ->assertOk()->assertSee(route('media-requests.show', $request), false);
});

test('a person who can never have such items is refused and a guest sent to login', function () {
    $roleless = Activity::withoutRecording(fn () => User::factory()->create(['employee_id' => insertHrEmployee()]));

    $this->actingAs($roleless)->get(route('media-requests.approvals'))->assertForbidden();
    auth()->logout();
    $this->get(route('media-requests.approvals'))->assertRedirect(route('login'));
});

test('with the Media switch on, the waiting time is an hc-hr tag', function () {
    waitingRequest(S::MediaApproval, 'Waiting');

    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->people['manager'])->test(APPROVALS)->html())->not->toContain('hc-tag');

    config(['ui-switch.media' => true]);
    Livewire::actingAs($this->people['manager'])->test(APPROVALS)
        ->assertSeeHtml('data-test="approval-waiting"')
        ->assertSeeHtml('hc-tag hc-tag--');
});
