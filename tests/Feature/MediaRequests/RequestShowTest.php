<?php

use App\Enums\MediaCollection;
use App\Models\Activity;
use App\Models\Media;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The request page (M08): who may open it, what it shows, the steps each
| person is offered now, and what happens to a step they may not take.
*/

const SHOW = 'media-requests::requests.show';

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'approver' => userWithRole('Managers', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'outsider' => userWithRole('Team Member', insertHrEmployee()),
    ];
    $this->program = Program::factory()->create(['manager_id' => $this->people['approver']->employee_id]);
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function showRequest(S $status, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'title' => 'Spring Event',
        'answers' => ['format' => 'poster', 'versions' => ['print']],
        'status' => $status,
        'status_changed_at' => now()->subDays(2),
        ...$attributes,
    ]));
}

test('the requester, the approver, the manager and the team open the page', function (string $who) {
    $request = showRequest(S::ProgramApproval);

    $this->actingAs($this->people[$who])->get(route('media-requests.show', $request))->assertOk()
        ->assertSee($request->reference)
        ->assertSee(S::ProgramApproval->label())
        ->assertSee(__('media_requests.show.answers'));
})->with(['requester', 'approver', 'manager', 'member']);

test('an outsider is refused and a guest sent to login', function () {
    $request = showRequest(S::ProgramApproval);

    $this->actingAs($this->people['outsider'])->get(route('media-requests.show', $request))->assertForbidden();
    Livewire::actingAs($this->people['outsider'])->test(SHOW, ['mediaRequest' => $request])->assertForbidden();
    auth()->logout();
    $this->get(route('media-requests.show', $request))->assertRedirect(route('login'));
});

test('the page shows the facts, the answers, the files by group and the messages', function () {
    $request = showRequest(S::InProgress, ['assignee_id' => $this->people['member']->employee_id, 'result_link' => 'https://example.com/result']);
    Media::factory()->inCollection(MediaCollection::MediaRequestDraft)->create([
        'mediable_type' => 'media_request', 'mediable_id' => $request->id, 'original_name' => 'draft-one.png', 'type' => 'png', 'mime_type' => 'image/png',
    ]);
    $request->comments()->create(['employee_id' => $this->people['member']->employee_id, 'body' => 'Working on it']);

    $this->actingAs($this->people['requester'])->get(route('media-requests.show', $request))->assertOk()
        ->assertSee('Spring Event')
        ->assertSee(__('media_requests.catalog')['o.format.poster'])
        ->assertSee('draft-one.png')
        ->assertSee(__('media_requests.files.draft'))
        ->assertSee('https://example.com/result')
        ->assertSee('Working on it')
        ->assertSeeHtml('data-test="request-holder"');
});

test('the page reads in Arabic', function () {
    app()->setLocale('ar');
    $request = showRequest(S::MediaApproval);

    $this->actingAs($this->people['requester'])->get(route('media-requests.show', $request))->assertOk()
        ->assertSee('تفاصيل الطلب')
        ->assertSee('بانتظار مدير الميديا');
});

test('each person is offered exactly the steps they may take', function () {
    $request = showRequest(S::ProgramApproval);

    Livewire::actingAs($this->people['approver'])->test(SHOW, ['mediaRequest' => $request])
        ->assertSeeHtml('data-test="act-approveProgram"')
        ->assertSeeHtml('data-test="act-reject"')
        ->assertDontSeeHtml('data-test="act-approveMedia"');

    Livewire::actingAs($this->people['requester'])->test(SHOW, ['mediaRequest' => $request])
        ->assertDontSeeHtml('data-test="act-approveProgram"')
        ->assertDontSeeHtml('data-test="act-reject"')
        ->assertSeeHtml('data-test="act-cancel"')
        ->assertSeeHtml('data-test="edit-request"');
});

test('the program approver approves from the dialog', function () {
    $request = showRequest(S::ProgramApproval);

    Livewire::actingAs($this->people['approver'])->test(SHOW, ['mediaRequest' => $request])
        ->call('act', 'approveProgram')
        ->assertSet('showStepModal', true)
        ->set('note', 'Fine by me')
        ->call('takeStep')
        ->assertSet('showStepModal', false);

    expect($request->fresh()->status)->toBe(S::MediaApproval);
});

test('the media manager approves with a priority, a date and an assignee', function () {
    $request = showRequest(S::MediaApproval);

    Livewire::actingAs($this->people['manager'])->test(SHOW, ['mediaRequest' => $request])
        ->call('act', 'approveMedia')
        ->set('priority', 'high')
        ->set('assigneeId', (string) $this->people['member']->employee_id)
        ->call('takeStep')
        ->assertHasNoErrors();

    $fresh = $request->fresh();
    expect($fresh->status)->toBe(S::Assigned)
        ->and($fresh->priority)->toBe('high')
        ->and($fresh->assignee_id)->toBe($this->people['member']->employee_id);
});

test('a team member takes a step with one click', function () {
    $request = showRequest(S::ToClaim);

    Livewire::actingAs($this->people['member'])->test(SHOW, ['mediaRequest' => $request])
        ->assertSeeHtml('data-test="act-claim"')
        ->call('act', 'claim');

    expect($request->fresh()->status)->toBe(S::Assigned)
        ->and($request->fresh()->assignee_id)->toBe($this->people['member']->employee_id);
});

test('the assignee sends a result only with a link or a file, and with the checklist ticked', function () {
    $request = showRequest(S::InProgress, ['assignee_id' => $this->people['member']->employee_id]);
    $component = Livewire::actingAs($this->people['member'])->test(SHOW, ['mediaRequest' => $request])
        ->call('act', 'sendResult')
        ->call('takeStep')
        ->assertHasErrors(['link']);

    $component->set('link', 'https://example.com/work')
        ->call('takeStep')
        ->assertHasErrors(['checks']);

    $component->set('checks', ['text', 'logo', 'facts', 'versions'])
        ->call('takeStep')
        ->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(S::InternalReview)
        ->and($request->fresh()->result_link)->toBe('https://example.com/work');
});

test('a step needs its note, and the dialog stays open until it has one', function () {
    $request = showRequest(S::MediaApproval);

    Livewire::actingAs($this->people['manager'])->test(SHOW, ['mediaRequest' => $request])
        ->call('act', 'reject')
        ->call('takeStep')
        ->assertHasErrors(['note'])
        ->assertSet('showStepModal', true)
        ->set('note', 'Out of scope')
        ->call('takeStep');

    expect($request->fresh()->status)->toBe(S::Rejected);
});

test('a step the person may not take is hidden and refused without changing the request', function () {
    $request = showRequest(S::MediaApproval);

    Livewire::actingAs($this->people['requester'])->test(SHOW, ['mediaRequest' => $request])
        ->assertDontSeeHtml('data-test="act-approveMedia"')
        ->call('act', 'approveMedia')
        ->assertSet('showStepModal', false)
        ->call('act', 'reject')
        ->assertSet('showStepModal', false);

    expect($request->fresh()->status)->toBe(S::MediaApproval);
});

test('an unknown step is a 404, not a crash', function () {
    Livewire::actingAs($this->people['manager'])->test(SHOW, ['mediaRequest' => showRequest(S::MediaApproval)])
        ->call('act', 'deleteEverything')
        ->assertNotFound();
});

test('a step taken on a stale page ends in a message, not an error page', function () {
    $request = showRequest(S::ProgramApproval);
    $component = Livewire::actingAs($this->people['approver'])->test(SHOW, ['mediaRequest' => $request])
        ->call('act', 'approveProgram');

    $request->forceFill(['status' => S::Cancelled])->save();

    $component->call('takeStep')->assertHasNoErrors()->assertSet('showStepModal', false);

    expect($request->fresh()->status)->toBe(S::Cancelled);
});

test('people write on an open request, and an empty message is refused', function () {
    $request = showRequest(S::InProgress, ['assignee_id' => $this->people['member']->employee_id]);

    Livewire::actingAs($this->people['requester'])->test(SHOW, ['mediaRequest' => $request])
        ->call('sendComment')
        ->assertHasErrors(['body'])
        ->set('body', 'Please add the logo')
        ->call('sendComment')
        ->assertHasNoErrors()
        ->assertSee('Please add the logo');

    expect($request->comments()->where('body', 'Please add the logo')->exists())->toBeTrue();
});

test('no message form once the request is closed', function () {
    Livewire::actingAs($this->people['requester'])->test(SHOW, ['mediaRequest' => showRequest(S::Cancelled)])
        ->assertDontSeeHtml('data-test="comment-form"');
});

test('with the Media switch on, the status and the steps are hc-hr components and still work', function () {
    $request = showRequest(S::ToClaim);

    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->people['member'])->test(SHOW, ['mediaRequest' => $request])->html())
        ->not->toContain('hc-chip')->not->toContain('hc-btn');

    config(['ui-switch.media' => true]);
    Livewire::actingAs($this->people['member'])->test(SHOW, ['mediaRequest' => $request])
        ->assertSeeHtml('hc-chip hc-chip--wait')
        ->assertSeeHtml('hc-btn hc-btn--primary')
        ->assertSeeHtml('data-test="act-claim"')
        ->call('act', 'claim');

    expect($request->fresh()->status)->toBe(S::Assigned);
});

test('with the Media switch on, the message form sends with an hc-hr button', function () {
    $request = showRequest(S::MediaApproval);

    config(['ui-switch.media' => true]);
    $page = Livewire::actingAs($this->people['requester'])->test(SHOW, ['mediaRequest' => $request]);
    expect($page->html())->toMatch('/<button[^>]*hc-btn--primary[^>]*data-test="send-comment"/');

    $page->set('body', 'Any news?')->call('sendComment')->assertHasNoErrors();
    expect($request->comments()->count())->toBe(1);
});
