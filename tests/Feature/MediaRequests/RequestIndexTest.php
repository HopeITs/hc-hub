<?php

use App\Models\Activity;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| My requests (M09): the list holds what a person asked, was given or
| approves, never more than the policy lets them open.
*/

const MY_REQUESTS = 'media-requests::requests.index';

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
function listedRequest(string $who, string $title, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->people[$who]->employee_id,
        'program_id' => test()->program->id,
        'title' => $title,
        'status' => S::MediaApproval,
        'status_changed_at' => now(),
        ...$attributes,
    ]));
}

test('the list holds what the person asked, was assigned or approves, and nothing else', function () {
    listedRequest('requester', 'Mine Poster');
    listedRequest('outsider', 'Someone Elses Poster', ['program_id' => $this->otherProgram->id]);
    listedRequest('outsider', 'Assigned Photos', ['service' => '002', 'type' => 'shoot', 'status' => S::Assigned, 'assignee_id' => $this->people['member']->employee_id, 'program_id' => $this->otherProgram->id]);

    Livewire::actingAs($this->people['requester'])->test(MY_REQUESTS)
        ->assertSee('Mine Poster')
        ->assertDontSee('Someone Elses Poster')
        ->assertDontSee('Assigned Photos');

    Livewire::actingAs($this->people['member'])->test(MY_REQUESTS)
        ->assertSee('Assigned Photos')
        ->assertDontSee('Mine Poster')
        ->assertDontSee('Someone Elses Poster');

    Livewire::actingAs($this->people['approver'])->test(MY_REQUESTS)
        ->assertSee('Mine Poster')
        ->assertDontSee('Someone Elses Poster');

    Livewire::actingAs($this->people['outsider'])->test(MY_REQUESTS)
        ->assertSee('Someone Elses Poster')
        ->assertSee('Assigned Photos')
        ->assertDontSee('Mine Poster');
});

test('the scopes follow the policy: what a user can list is what they can open', function () {
    $requests = [
        listedRequest('requester', 'A'),
        listedRequest('outsider', 'B', ['program_id' => $this->otherProgram->id]),
        listedRequest('outsider', 'C', ['program_id' => null, 'status' => S::Assigned, 'assignee_id' => $this->people['member']->employee_id]),
    ];

    foreach ($this->people as $name => $user) {
        $opens = collect($requests)->filter(fn (MediaRequest $request): bool => $user->can('view', $request))->pluck('id')->all();
        $listed = MediaRequest::query()->visibleTo($user)->pluck('id')->all();
        $involved = MediaRequest::query()->involving($user)->pluck('id')->all();

        expect($listed)->toEqualCanonicalizing($opens, $name)
            ->and(array_diff($involved, $opens))->toBe([], $name);
    }
});

test('the status filter, the service filter and the search narrow the list', function () {
    listedRequest('requester', 'Spring Poster');
    listedRequest('requester', 'Gala Photos', ['service' => '002', 'type' => 'shoot']);
    listedRequest('requester', 'Old Banner', ['status' => S::Delivered, 'delivered_at' => now()]);
    listedRequest('requester', 'Declined Flyer', ['status' => S::Rejected]);

    Livewire::actingAs($this->people['requester'])->test(MY_REQUESTS)
        ->set('stage', 'open')->assertSee('Spring Poster')->assertSee('Gala Photos')->assertDontSee('Old Banner')->assertDontSee('Declined Flyer')
        ->set('stage', S::Delivered->value)->assertSee('Old Banner')->assertDontSee('Spring Poster')
        ->set('stage', 'closed')->assertSee('Declined Flyer')->assertDontSee('Old Banner')
        ->set('stage', '')->set('service', '002')->assertSee('Gala Photos')->assertDontSee('Spring Poster')
        ->set('service', '')->set('search', 'spring')->assertSee('Spring Poster')->assertDontSee('Gala Photos')
        ->call('clearFilters')->assertSet('search', '')->assertSee('Gala Photos')
        ->set('stage', 'nonsense')->assertSet('stage', '');
});

test('the list is paged', function () {
    foreach (range(1, 17) as $number) {
        listedRequest('requester', 'Paged '.str_pad((string) $number, 2, '0', STR_PAD_LEFT), ['reference' => 'MR-PAGED-'.$number]);
    }

    $component = Livewire::actingAs($this->people['requester'])->test(MY_REQUESTS);

    expect($component->instance()->requests->total())->toBe(17)
        ->and($component->instance()->requests->count())->toBe(15)
        ->and($component->instance()->figures['total'])->toBe(17);
});

test('each row links to the request and the page offers a new request', function () {
    $request = listedRequest('requester', 'Linked Poster');

    $this->actingAs($this->people['requester'])->get(route('media-requests.index'))
        ->assertOk()
        ->assertSee('Linked Poster')
        ->assertSee(route('media-requests.show', $request), false)
        ->assertSee(route('media-requests.create'), false);
});

test('a person without the permission is refused and a guest sent to login', function () {
    $roleless = Activity::withoutRecording(fn () => User::factory()->create(['employee_id' => insertHrEmployee()]));

    $this->actingAs($roleless)->get(route('media-requests.index'))->assertForbidden();
    auth()->logout();
    $this->get(route('media-requests.index'))->assertRedirect(route('login'));
});

test('with the Media switch on, status, rush and late are hc-hr status chips and tags', function () {
    listedRequest('requester', 'Late Rush', ['rush_reason' => 'Event moved', 'needed_by' => now()->subDays(3), 'status_changed_at' => now()->subDays(20)]);

    config(['ui-switch.media' => false]);
    expect(Livewire::actingAs($this->people['requester'])->test(MY_REQUESTS)->html())
        ->not->toContain('hc-chip')->not->toContain('hc-tag');

    config(['ui-switch.media' => true]);
    expect(Livewire::actingAs($this->people['requester'])->test(MY_REQUESTS)->html())
        ->toContain('hc-chip hc-chip--wait')
        ->toContain('hc-tag hc-tag--rush');
});
