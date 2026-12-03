<?php

use App\Models\NotificationMute;
use App\Models\UserNotification;
use App\Notifications\AppNotification;
use App\Notifications\Delivery\ReceivableModules;
use App\Notifications\NotificationPresenter;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Notifications\MediaRequestNotices;
use Modules\MediaRequests\Notifications\Recipients\MediaRequestRecipients;
use Modules\MediaRequests\Support\MediaTeam;

/*
| Who the media request notices reach (M07): the old app's recipients per
| step, on the hub's one notification class, module `media-requests`.
*/

/**
 * A request with every role in place: a requester, the program approver, the
 * media manager, two team members (one is the assignee) and an outsider.
 *
 * @return array{request: MediaRequest, people: array<string, User>}
 */
function mediaScene(Status $status = Status::MediaApproval, bool $assigned = true, bool $withApprover = true): array
{
    $people = [
        'requester' => userWithRole('Team Member'),
        'approver' => userWithRole('Managers'),
        'manager' => userWithRole('General Manager'),
        'member' => userWithRole('Media Team'),
        'assignee' => userWithRole('Media Team'),
        'outsider' => userWithRole('Team Member'),
    ];
    $program = Program::factory()->create(['manager_id' => $withApprover ? $people['approver']->employee_id : null]);
    app(MediaTeam::class)->flush();

    $request = MediaRequest::factory()->create([
        'requester_id' => $people['requester']->employee_id,
        'assignee_id' => $assigned ? $people['assignee']->employee_id : null,
        'program_id' => $program->id,
        'status' => $status,
        'status_changed_at' => now(),
    ]);

    freshNotificationFake();

    return ['request' => $request, 'people' => $people];
}

/**
 * Setting the scene fans out its own notices (a new program, say); a test
 * that faked notifications starts counting only after it.
 */
function freshNotificationFake(): void
{
    if (Notification::getFacadeRoot() instanceof NotificationFake) {
        Notification::fake();
    }
}

/**
 * Take a step as someone who has no account, so nobody is excluded as the actor.
 */
function takeStep(MediaRequest $request, string $step, ?int $actorEmployeeId = null): void
{
    app(MediaRequestNotices::class)->step(new MediaRequestStepTaken(
        $request, $step, $request->status, $request->status, $actorEmployeeId ?? insertHrEmployee(),
    ));
}

/**
 * @param  list<string>  $expected  names in $people that must be told; everyone else must not
 * @param  array<string, User>  $people
 */
function expectToldOnly(array $expected, array $people): void
{
    foreach ($people as $name => $user) {
        in_array($name, $expected, true)
            ? Notification::assertSentTo($user, AppNotification::class)
            : Notification::assertNotSentTo($user, AppNotification::class);
    }
}

dataset('steps and who hears', [
    'a ready file asked for' => ['pack_requested', Status::Delivery, ['member', 'assignee']],
    'edited' => ['edited', Status::MediaApproval, ['manager']],
    'program approved' => ['program_approved', Status::MediaApproval, ['manager', 'requester']],
    'released to the team' => ['media_approved', Status::ToClaim, ['member', 'assignee', 'requester']],
    'released to a person' => ['media_approved', Status::Assigned, ['assignee', 'requester']],
    'assigned' => ['assigned', Status::Assigned, ['assignee', 'requester']],
    'claimed' => ['claimed', Status::Assigned, ['requester']],
    'started' => ['started', Status::InProgress, ['requester']],
    'draft shared' => ['draft_shared', Status::InProgress, ['requester']],
    'result sent to the manager' => ['result_sent', Status::InternalReview, ['manager']],
    'result sent to the requester' => ['result_sent', Status::RequesterReview, ['requester', 'approver']],
    'internal check passed' => ['internal_approved', Status::RequesterReview, ['requester', 'approver']],
    'returned to the designer' => ['returned_to_designer', Status::InProgress, ['assignee']],
    'result approved' => ['result_approved', Status::Delivery, ['assignee']],
    'changes requested' => ['changes_requested', Status::InProgress, ['assignee']],
    'ready' => ['ready', Status::Delivery, ['requester']],
    'delivered' => ['delivered', Status::Delivered, ['requester', 'approver']],
    'text approved' => ['text_approved', Status::TextReview, ['manager', 'requester']],
    'published' => ['published', Status::Delivered, ['requester', 'approver']],
    'information asked' => ['info_requested', Status::NeedsInfo, ['requester']],
    'replied' => ['replied', Status::MediaApproval, ['manager']],
    'rejected' => ['rejected', Status::Rejected, ['requester']],
    'held' => ['held', Status::OnHold, ['requester']],
    'cancelled' => ['cancelled', Status::Cancelled, ['assignee', 'manager']],
    'nudged' => ['nudged', Status::InProgress, ['assignee']],
    'commented' => ['commented', Status::InProgress, ['requester', 'assignee', 'manager', 'approver']],
]);

test('each step tells the people the old app told', function (string $step, Status $status, array $expected) {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene($status);

    takeStep($request, $step);

    expectToldOnly($expected, $people);
})->with('steps and who hears');

test('a filed request tells whoever must approve it first', function (Status $status, string $approverName) {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene($status);

    takeStep($request, 'submitted', $people['requester']->employee_id);

    expectToldOnly([$approverName], $people);
})->with([
    'the program approver' => [Status::ProgramApproval, 'approver'],
    'the media manager' => [Status::MediaApproval, 'manager'],
]);

test('a resumed request tells whoever holds it', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::ProgramApproval);

    takeStep($request, 'resumed');

    expectToldOnly(['approver'], $people);
});

test('a LinkedIn request released by the media side also tells the media manager', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::ToClaim);
    $request->update(['service' => '004']);

    takeStep($request, 'media_approved');

    expectToldOnly(['member', 'assignee', 'requester', 'manager'], $people);
});

test('a request filed for someone else tells that someone', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::MediaApproval);

    takeStep($request, 'submitted', $people['member']->employee_id);

    expectToldOnly(['manager', 'requester'], $people);
});

test('nobody is told about their own step', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);

    takeStep($request, 'commented', $people['requester']->employee_id);
    expectToldOnly(['assignee', 'manager', 'approver'], $people);

    Notification::fake();
    takeStep($request, 'commented', $people['approver']->employee_id);
    expectToldOnly(['requester', 'assignee', 'manager'], $people);
});

test('a step on a request nobody holds tells nobody', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress, assigned: false);

    takeStep($request, 'returned_to_designer');
    takeStep($request, 'nudged');

    expectToldOnly([], $people);
});

test('a program without an approver tells only the requester on delivery', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::Delivered, withApprover: false);

    takeStep($request, 'delivered');

    expectToldOnly(['requester'], $people);
});

test('people without an account are left out', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);
    $request->update(['assignee_id' => insertHrEmployee()]);

    takeStep($request->refresh(), 'changes_requested');

    expectToldOnly([], $people);
});

test('a message still reaches an administrator when the media manager has no account', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);
    $people['manager']->delete();
    app(MediaTeam::class)->flush();
    $admin = userWithRole('Super Admin');

    takeStep($request, 'commented');

    Notification::assertSentTo($admin, AppNotification::class);
});

test('the payload names the module, subject, actor and a link to the media requests', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);
    $actor = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Saleh');

    takeStep($request, 'started', $actor);

    Notification::assertSentTo($people['requester'], AppNotification::class, function (AppNotification $notification) use ($request): bool {
        $payload = $notification->payload;

        return $payload->module === 'media-requests'
            && $payload->key === 'notifications.events.media_request.started'
            && $payload->subjectType === 'media_request'
            && $payload->subjectId === $request->id
            && $payload->link === ['route' => 'media-requests.show', 'parameters' => ['mediaRequest' => $request->id]]
            && $payload->params['subject'] === $request->activityLabel()
            && $payload->params['actor']['localized']['en'] === 'Lina Saleh';
    });
});

test('the notice is stored and reads as a sentence in english and arabic', function () {
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);
    $actor = insertHrEmployee(firstNameEn: 'Lina', lastNameEn: 'Saleh', firstNameAr: 'لينا', lastNameAr: 'صالح');

    takeStep($request, 'started', $actor);

    $row = UserNotification::query()->where('notifiable_id', $people['requester']->id)->sole();
    $presenter = app(NotificationPresenter::class);

    expect($row->module)->toBe('media-requests')
        ->and($presenter->sentence($row->data, 'en'))->toContain('Lina Saleh')->toContain($request->title)
        ->and($presenter->sentence($row->data, 'ar'))->toContain('لينا صالح')->toContain($request->title);
});

test('the listener tells the people when the workflow raises the event', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::InProgress);

    MediaRequestStepTaken::dispatch($request, 'started', Status::Assigned, Status::InProgress, insertHrEmployee());

    expectToldOnly(['requester'], $people);
});

test('the module is registered for notification preferences', function () {
    $user = userWithRole('Team Member');

    expect(config('notifications.modules.media-requests'))->toBe(MediaRequestRecipients::class)
        ->and(config('notifications.open_modules'))->toContain('media-requests')
        ->and(config('notifications.module_icons'))->toHaveKey('media-requests')
        ->and(app(ReceivableModules::class)->receives($user, 'media-requests'))->toBeTrue()
        ->and(__('notifications.modules.media-requests', [], 'ar'))->not->toBe('notifications.modules.media-requests');
});

test('a muted module silences copies but not the person addressed', function () {
    Notification::fake();
    ['request' => $request, 'people' => $people] = mediaScene(Status::Delivered);
    foreach (['requester', 'approver'] as $name) {
        NotificationMute::query()->create(['user_id' => $people[$name]->id, 'module' => 'media-requests']);
    }

    takeStep($request, 'delivered');

    expectToldOnly(['requester'], $people);
});
