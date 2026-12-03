<?php

use App\Models\UserNotification;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPresenter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Console\MediaRequestsSchedule;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The scheduled reminders (M07): media-requests:remind before and after a
| needed-by date, media-requests:review-alert for a result waiting for the
| media manager. The days below: 2026-12-06 is a Sunday, the 7th a Monday.
*/

/**
 * @return array<string, User>
 */
function reminderPeople(): array
{
    $people = [
        'requester' => userWithRole('Team Member'),
        'approver' => userWithRole('Managers'),
        'manager' => userWithRole('General Manager'),
        'assignee' => userWithRole('Media Team'),
    ];
    app(MediaTeam::class)->flush();

    return $people;
}

/**
 * @param  array<string, User>  $people
 * @param  array<string, mixed>  $attributes
 */
function reminderRequest(array $people, array $attributes = []): MediaRequest
{
    $program = Program::factory()->create(['manager_id' => $people['approver']->employee_id]);

    $request = MediaRequest::factory()->create([
        'requester_id' => $people['requester']->employee_id,
        'assignee_id' => $people['assignee']->employee_id,
        'program_id' => $program->id,
        'status' => Status::InProgress,
        'status_changed_at' => now(),
        ...$attributes,
    ]);

    // Setting the scene fans out its own notices; count only what the command sends.
    if (Notification::getFacadeRoot() instanceof NotificationFake) {
        Notification::fake();
    }

    return $request;
}

/**
 * @param  array<string, User>  $people
 * @param  list<string>  $expected
 */
function expectReminded(array $expected, array $people): void
{
    foreach ($people as $name => $user) {
        in_array($name, $expected, true)
            ? Notification::assertSentTo($user, AppNotification::class)
            : Notification::assertNotSentTo($user, AppNotification::class);
    }
}

function damascus(string $time): void
{
    test()->travelTo(Carbon::parse($time, 'Asia/Damascus'));
}

test('a request due on the next working day reminds whoever holds it', function () {
    Notification::fake();
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    $request = reminderRequest($people, ['needed_by' => '2026-12-08']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded(['assignee'], $people);
    Notification::assertSentTo($people['assignee'], AppNotification::class, fn (AppNotification $n): bool => $n->payload->key === 'notifications.events.media_request.due_soon'
        && $n->payload->subjectId === $request->id
        && $n->payload->link['route'] === 'media-requests.show');
    expect($request->refresh()->last_reminded_on?->toDateString())->toBe('2026-12-07');
});

test('a request due today reminds whoever holds it', function () {
    Notification::fake();
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    reminderRequest($people, ['needed_by' => '2026-12-07']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded(['assignee'], $people);
    Notification::assertSentTo($people['assignee'], AppNotification::class, fn (AppNotification $n): bool => $n->payload->key === 'notifications.events.media_request.due_today');
});

test('a late request reminds its holder, the assignee and the media manager', function () {
    Notification::fake();
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    reminderRequest($people, ['status' => Status::RequesterReview, 'needed_by' => '2026-12-03']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded(['requester', 'assignee', 'manager'], $people);
    Notification::assertSentTo($people['manager'], AppNotification::class, fn (AppNotification $n): bool => $n->payload->key === 'notifications.events.media_request.overdue');
});

test('a request is reminded once a day and again the next working day', function () {
    Notification::fake();
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    reminderRequest($people, ['needed_by' => '2026-12-07']);

    $this->artisan('media-requests:remind')->assertSuccessful();
    $this->artisan('media-requests:remind')->assertSuccessful();
    Notification::assertSentToTimes($people['assignee'], AppNotification::class, 1);

    damascus('2026-12-08 08:30');
    $this->artisan('media-requests:remind')->assertSuccessful();
    Notification::assertSentToTimes($people['assignee'], AppNotification::class, 2);
});

test('only open requests with a date in reach are reminded', function (array $attributes) {
    Notification::fake();
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    reminderRequest($people, $attributes);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded([], $people);
})->with([
    'on hold' => [['status' => Status::OnHold, 'needed_by' => '2026-12-07', 'held_by' => 'media_manager']],
    'delivered' => [['status' => Status::Delivered, 'needed_by' => '2026-12-03']],
    'cancelled' => [['status' => Status::Cancelled, 'needed_by' => '2026-12-03']],
    'a date further away' => [['needed_by' => '2026-12-20']],
    'no date' => [['needed_by' => null]],
    'already reminded today' => [['needed_by' => '2026-12-07', 'last_reminded_on' => '2026-12-07']],
]);

test('no reminders go out on a day off', function () {
    Notification::fake();
    damascus('2026-12-06 08:30');
    $people = reminderPeople();
    $request = reminderRequest($people, ['needed_by' => '2026-12-03']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded([], $people);
    expect($request->refresh()->last_reminded_on)->toBeNull();
});

test('on a friday a request due on monday is due soon', function () {
    Notification::fake();
    damascus('2026-12-04 08:30');
    $people = reminderPeople();
    reminderRequest($people, ['needed_by' => '2026-12-07']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    expectReminded(['assignee'], $people);
});

test('a reminder reads as a sentence in english and arabic', function (string $kind, string $date) {
    damascus('2026-12-07 08:30');
    $people = reminderPeople();
    $request = reminderRequest($people, ['needed_by' => $date, 'title' => 'Winter poster']);

    $this->artisan('media-requests:remind')->assertSuccessful();

    $data = UserNotification::query()->where('notifiable_id', $people['assignee']->id)->sole()->data;
    $presenter = app(NotificationPresenter::class);

    expect($data['key'])->toBe('notifications.events.media_request.'.$kind)
        ->and($presenter->sentence($data, 'en'))->toContain('Winter poster')->toContain('Dec')
        ->and($presenter->sentence($data, 'ar'))->toContain('Winter poster')->not->toContain('notifications.events');
})->with([
    'due soon' => ['due_soon', '2026-12-08'],
    'due today' => ['due_today', '2026-12-07'],
    'overdue' => ['overdue', '2026-12-03'],
]);

test('a result waiting half a working day tells the media manager once', function () {
    Notification::fake();
    damascus('2026-12-07 14:00');
    $people = reminderPeople();
    $request = reminderRequest($people, ['status' => Status::InternalReview, 'status_changed_at' => Carbon::parse('2026-12-07 09:30', 'Asia/Damascus')]);

    $this->artisan('media-requests:review-alert')->assertSuccessful();
    $this->artisan('media-requests:review-alert')->assertSuccessful();

    expectReminded(['manager'], $people);
    Notification::assertSentToTimes($people['manager'], AppNotification::class, 1);
    Notification::assertSentTo($people['manager'], AppNotification::class, fn (AppNotification $n): bool => $n->payload->key === 'notifications.events.media_request.review_waiting');
    expect($request->refresh()->review_alerted_at)->not->toBeNull();
});

test('a result sent again is alerted again', function () {
    Notification::fake();
    damascus('2026-12-07 14:00');
    $people = reminderPeople();
    $request = reminderRequest($people, ['status' => Status::InternalReview, 'status_changed_at' => Carbon::parse('2026-12-07 09:00', 'Asia/Damascus')]);

    $this->artisan('media-requests:review-alert')->assertSuccessful();
    $request->forceFill(['status_changed_at' => Carbon::parse('2026-12-07 14:10', 'Asia/Damascus')])->saveQuietly();
    damascus('2026-12-08 11:00');
    $this->artisan('media-requests:review-alert')->assertSuccessful();

    Notification::assertSentToTimes($people['manager'], AppNotification::class, 2);
});

test('a result is not alerted before it has waited, and only working minutes count', function (string $changedAt, string $now) {
    Notification::fake();
    damascus($now);
    $people = reminderPeople();
    reminderRequest($people, ['status' => Status::InternalReview, 'status_changed_at' => Carbon::parse($changedAt, 'Asia/Damascus')]);

    $this->artisan('media-requests:review-alert')->assertSuccessful();

    expectReminded([], $people);
})->with([
    'an hour' => ['2026-12-07 13:00', '2026-12-07 14:00'],
    'a weekend between' => ['2026-12-04 16:30', '2026-12-07 09:30'],
    'the night between' => ['2026-12-07 16:00', '2026-12-08 09:30'],
]);

test('only results waiting for the media manager are alerted', function () {
    Notification::fake();
    damascus('2026-12-07 16:00');
    $people = reminderPeople();
    reminderRequest($people, ['status' => Status::RequesterReview, 'status_changed_at' => Carbon::parse('2026-12-07 09:00', 'Asia/Damascus')]);

    $this->artisan('media-requests:review-alert')->assertSuccessful();

    expectReminded([], $people);
});

it('schedules the reminders in the timezone the module is configured for', function () {
    config(['media-requests.work.timezone' => 'Europe/Berlin']);
    $schedule = new Schedule;

    (new MediaRequestsSchedule)->schedule($schedule);

    expect(collect($schedule->events())->map(fn ($event) => (string) $event->timezone)->unique()->values()->all())->toBe(['Europe/Berlin']);
});
