<?php

use App\Models\Activity;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The team board (M09): media team and manager only, requests by stage,
| filters, and claim / start through the workflow.
*/

const BOARD = 'media-requests::requests.board';

beforeEach(function () {
    $this->people = [
        'requester' => userWithRole('Team Member', insertHrEmployee()),
        'approver' => userWithRole('Managers', insertHrEmployee()),
        'manager' => userWithRole('General Manager', insertHrEmployee()),
        'member' => userWithRole('Media Team', insertHrEmployee()),
        'colleague' => userWithRole('Media Team', insertHrEmployee()),
    ];
    $this->program = Program::factory()->create(['manager_id' => $this->people['approver']->employee_id]);
    $this->otherProgram = Program::factory()->create();
    app(MediaTeam::class)->flush();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function boardRequest(S $status, string $title, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people['requester']->employee_id,
        'program_id' => test()->program->id,
        'title' => $title,
        'status' => $status,
        'status_changed_at' => now(),
        'media_approved_at' => now(),
        ...$attributes,
    ]));
}

/**
 * @return array<int, string> titles in a column
 */
function boardColumnTitles(Testable $component, string $column): array
{
    return $component->instance()->columns[$column]->pluck('title')->all();
}

test('the team and the manager open the board; everyone else is refused', function () {
    foreach (['member', 'manager'] as $who) {
        $this->actingAs($this->people[$who])->get(route('media-requests.board'))->assertOk();
    }

    foreach (['requester', 'approver'] as $who) {
        $this->actingAs($this->people[$who])->get(route('media-requests.board'))->assertForbidden();
        Livewire::actingAs($this->people[$who])->test(BOARD)->assertForbidden();
    }

    auth()->logout();
    $this->get(route('media-requests.board'))->assertRedirect(route('login'));
});

test('requests sit in their stage; paused ones stay where they paused, closed and old ones are left out', function () {
    boardRequest(S::MediaApproval, 'In Approval');
    boardRequest(S::ToClaim, 'In The Pool');
    boardRequest(S::InProgress, 'In Work', ['assignee_id' => $this->people['member']->employee_id]);
    boardRequest(S::InternalReview, 'In Check');
    boardRequest(S::RequesterReview, 'In Review');
    boardRequest(S::Delivery, 'In Finish');
    boardRequest(S::NeedsInfo, 'Asked', ['return_to' => S::ToClaim]);
    boardRequest(S::Delivered, 'Just Delivered', ['delivered_at' => now()->subDays(3)]);
    boardRequest(S::Delivered, 'Long Ago', ['delivered_at' => now()->subDays(45)]);
    boardRequest(S::Rejected, 'Turned Down');

    $board = Livewire::actingAs($this->people['member'])->test(BOARD);

    expect(boardColumnTitles($board, 'approval'))->toBe(['In Approval'])
        ->and(boardColumnTitles($board, 'claim'))->toEqualCanonicalizing(['In The Pool', 'Asked'])
        ->and(boardColumnTitles($board, 'work'))->toBe(['In Work'])
        ->and(boardColumnTitles($board, 'int'))->toBe(['In Check'])
        ->and(boardColumnTitles($board, 'req'))->toBe(['In Review'])
        ->and(boardColumnTitles($board, 'finish'))->toBe(['In Finish'])
        ->and(boardColumnTitles($board, 'done'))->toBe(['Just Delivered']);

    $board->assertDontSee('Long Ago')->assertDontSee('Turned Down');
});

test('the filters narrow the board by assignee, service, program, priority and field', function () {
    $mine = $this->people['member']->employee_id;
    boardRequest(S::InProgress, 'Mine Design', ['assignee_id' => $mine, 'priority' => 'high']);
    boardRequest(S::InProgress, 'Theirs Photos', ['assignee_id' => $this->people['colleague']->employee_id, 'service' => '002', 'type' => 'shoot', 'priority' => 'low']);
    boardRequest(S::ToClaim, 'Free Design', ['program_id' => $this->otherProgram->id, 'priority' => null]);

    $board = Livewire::actingAs($this->people['member'])->test(BOARD);
    $titles = fn (): array => collect($board->instance()->columns)->flatten()->pluck('title')->all();

    expect($titles())->toEqualCanonicalizing(['Mine Design', 'Theirs Photos', 'Free Design']);

    $board->set('assignee', 'me');
    expect($titles())->toBe(['Mine Design']);

    $board->set('assignee', 'none');
    expect($titles())->toBe(['Free Design']);

    $board->set('assignee', (string) $this->people['colleague']->employee_id);
    expect($titles())->toBe(['Theirs Photos']);

    $board->set('assignee', '')->set('service', '002');
    expect($titles())->toBe(['Theirs Photos']);

    $board->set('service', '')->set('program', (string) $this->otherProgram->id);
    expect($titles())->toBe(['Free Design']);

    $board->set('program', '')->set('priority', 'high');
    expect($titles())->toBe(['Mine Design']);

    $board->set('priority', 'normal');
    expect($titles())->toBe(['Free Design']);

    $board->set('priority', '')->set('field', 'photo');
    expect($titles())->toBe(['Theirs Photos']);

    $board->set('field', 'bogus')->assertSet('field', '');
});

test('a team member claims a request from the pool', function () {
    $request = boardRequest(S::ToClaim, 'Up For Grabs');

    Livewire::actingAs($this->people['member'])->test(BOARD)
        ->assertSeeHtml('data-test="claim-'.$request->id.'"')
        ->call('claim', $request->id);

    expect($request->fresh())
        ->status->toBe(S::Assigned)
        ->assignee_id->toBe($this->people['member']->employee_id);
});

test('the assignee starts assigned work, and a stale or forbidden step changes nothing', function () {
    $assigned = boardRequest(S::Assigned, 'Ready To Start', ['assignee_id' => $this->people['member']->employee_id]);
    $taken = boardRequest(S::Assigned, 'Taken By Someone', ['assignee_id' => $this->people['colleague']->employee_id]);

    $board = Livewire::actingAs($this->people['member'])->test(BOARD)
        ->assertSeeHtml('data-test="start-'.$assigned->id.'"')
        ->assertDontSeeHtml('data-test="start-'.$taken->id.'"')
        ->call('start', $assigned->id)
        ->call('claim', $assigned->id)
        ->call('start', $taken->id);

    expect($assigned->fresh()->status)->toBe(S::InProgress)
        ->and($taken->fresh()->status)->toBe(S::Assigned);
});

test('with the Media switch on, the cards use hc-hr status chips and the claim button', function () {
    $request = boardRequest(S::ToClaim, 'In The Pool');

    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->people['member'])->test(BOARD)->html())
        ->not->toContain('hc-chip')->not->toContain('hc-btn');

    config(['ui-switch.media' => true]);
    Livewire::actingAs($this->people['member'])->test(BOARD)
        ->assertSeeHtml('hc-chip hc-chip--wait')
        ->assertSeeHtml('data-test="claim-'.$request->id.'"')
        ->assertSeeHtml('hc-btn hc-btn--primary hc-btn--sm')
        ->call('claim', $request->id);

    expect($request->fresh()->status)->toBe(S::Assigned);
});
