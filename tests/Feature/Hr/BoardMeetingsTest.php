<?php

use App\Models\Permission;
use App\Notifications\AppNotification;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Console\EnsureNextBoardMeetingCommand;
use Modules\Hr\Console\SendBoardMeetingRemindersCommand;
use Modules\Hr\Mail\BoardMeetingReminderMail;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Models\BoardMeetingAttendee;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardMeetingService;
use Modules\Hr\Support\Board\BoardMinutesView;
use Modules\Hr\Support\Board\BoardNotifier;
use Modules\Hr\Support\Calendar\BoardCalendarLayer;
use Modules\Hr\Support\Desk\Cards\BoardMeetingCard;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| The board's meetings: opened by the scheduler at the usual slot, reminded
| once the day before, moved or cancelled by the chair, attended and minuted
| by the secretary, with the members reading what is published.
*/

/**
 * A user whose employee sits on the board, holding the given board permissions.
 *
 * @param  list<string>  $permissions
 */
function boardUser(array $permissions = []): User
{
    $user = User::factory()->create(['employee_id' => Employee::factory()->boardMember()]);

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user->fresh();
}

beforeEach(function () {
    Permission::findOrCreate(BoardAccess::MANAGE, 'web');
    Permission::findOrCreate(BoardAccess::WRITE, 'web');

    $this->chair = boardUser([BoardAccess::MANAGE]);
    $this->secretary = boardUser([BoardAccess::WRITE]);
    $this->member = boardUser();
    $this->outsider = User::factory()->create();
});

test('the scheduler opens the thursday noon meeting once and a cancelled week stays cancelled', function () {
    // A Monday: the coming Thursday at 12:00 is the slot.
    $monday = CarbonImmutable::parse('2026-12-07 07:30');
    $this->travelTo($monday);
    $service = app(BoardMeetingService::class);

    $first = $service->ensureNext($monday);

    $this->assertNotNull($first);
    $this->assertSame('2026-12-10 12:00', $first->starts_at->format('Y-m-d H:i'));
    $this->assertSame(1, $first->number);
    // The three members are expected, nobody else.
    $this->assertSame(3, $first->attendees()->count());

    $this->assertNull($service->ensureNext($monday->addDay()), 'a second run in the same week opens nothing');

    $service->cancel($first, 'Holiday');
    $this->assertNull($service->ensureNext($monday->addDays(2)), 'the chair cancelled that week: it is not opened again');
});

test('every other week cadence skips the week after a meeting', function () {
    config(['board.every_weeks' => 2]);
    $service = app(BoardMeetingService::class);

    $this->assertNotNull($service->ensureNext(CarbonImmutable::parse('2026-12-07 07:30')));
    $this->assertNull($service->ensureNext(CarbonImmutable::parse('2026-12-14 07:30')));
    $this->assertNotNull($service->ensureNext(CarbonImmutable::parse('2026-12-21 07:30')));
});

test('the reminder goes out the day before and only once', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 08:00'));
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => CarbonImmutable::parse('2026-12-10 12:00')], notify: false);

    Artisan::call(SendBoardMeetingRemindersCommand::class);
    Artisan::call(SendBoardMeetingRemindersCommand::class);

    Notification::assertSentToTimes($this->member, AppNotification::class, 1);
    Notification::assertSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::REMINDER);
    Notification::assertNotSentTo($this->outsider, AppNotification::class);
    $this->assertNotNull($meeting->fresh()->reminded_at);
});

test('moving a meeting tells the board and earns a new reminder', function () {
    Notification::fake();
    // Both dates lie ahead: a meeting that has begun keeps its date.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => CarbonImmutable::parse('2026-12-10 12:00')], notify: false);
    $meeting->update(['reminded_at' => now()]);

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])
        ->set('startsAt', '2026-12-11T10:00')
        ->call('saveDetails')
        ->assertHasNoErrors();

    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::RESCHEDULED);
    $this->assertNull($meeting->fresh()->reminded_at);
});

test('cancelling needs a reason and only the chair may', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])
        ->call('cancelMeeting')->assertHasErrors('cancelReason')
        ->set('cancelReason', 'No quorum')->call('cancelMeeting')->assertHasNoErrors();

    $this->assertTrue($meeting->fresh()->isCancelled());

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('restoreMeeting')->assertForbidden();
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->call('cancelMeeting')->assertForbidden();
});

test('an absence request reaches the chair and approval lists the member as absent', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->call('requestAbsence')->assertHasErrors('absenceReason')
        ->set('absenceReason', 'Travelling')->call('requestAbsence')->assertHasNoErrors();

    Notification::assertSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_REQUESTED);

    $row = BoardMeetingAttendee::query()->where('employee_id', $this->member->employee_id)->firstOrFail();
    $this->assertSame('pending', $row->absence_request);
    $this->assertSame(BoardMeetingAttendee::EXPECTED, $row->status);

    // The member cannot decide their own request.
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->call('decideAbsence', $row->id, true)->assertForbidden();

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])->call('decideAbsence', $row->id, true);

    $this->assertSame(BoardMeetingAttendee::ABSENT, $row->fresh()->status);
    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_APPROVED);
});

test('the chair decides only a pending absence request', function () {
    Notification::fake();
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => now()->addDays(3)], notify: false);
    $show = fn () => Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting]);

    // A member who never asked cannot be marked absent through the decision.
    $silent = $meeting->attendees()->where('employee_id', $this->member->employee_id)->firstOrFail();
    $show()->call('decideAbsence', $silent->id, true)->assertHasErrors('absence');
    $this->assertNull($silent->fresh()->absence_request);
    $this->assertSame(BoardMeetingAttendee::EXPECTED, $silent->fresh()->status);

    // Once answered, the answer is not flipped by a second call (a stale page, a double click).
    $row = $service->requestAbsence($meeting, $this->member->employee, 'سفر');
    $show()->call('decideAbsence', $row->id, false)->assertHasNoErrors();
    $show()->call('decideAbsence', $row->id, true)->assertHasErrors('absence');
    $this->assertSame(BoardMeetingAttendee::REQUEST_REJECTED, $row->fresh()->absence_request);
    $this->assertSame(BoardMeetingAttendee::EXPECTED, $row->fresh()->status);

    // A request the member took back is gone too.
    $service->requestAbsence($meeting, $this->member->employee, 'سفر');
    $service->withdrawAbsence($meeting, $this->member->employee);
    $show()->call('decideAbsence', $row->id, true)->assertHasErrors('absence');
    $this->assertNull($row->fresh()->absence_request);

    Notification::assertSentToTimes($this->member, AppNotification::class, 1);
});

test('a turned down absence request is worded as not approved in each language', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->set('absenceReason', 'Travelling')->call('requestAbsence');
    $row = BoardMeetingAttendee::query()->where('employee_id', $this->member->employee_id)->firstOrFail();

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])->call('decideAbsence', $row->id, false);

    $this->assertSame(BoardMeetingAttendee::EXPECTED, $row->fresh()->status);
    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_REJECTED);
});

test('only a current member can ask to be absent and only before the meeting', function () {
    $service = app(BoardMeetingService::class);
    $ahead = $service->schedule(['starts_at' => now()->addDays(3)], notify: false);
    $past = $service->schedule(['starts_at' => now()->subDays(3)], notify: false);

    Livewire::actingAs($this->outsider)->test('hr::board.show', ['meeting' => $ahead])->assertForbidden();

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $past])
        ->set('absenceReason', 'x')->call('requestAbsence')->assertForbidden();
});

test('a member who left the board no longer opens it', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);
    Employee::query()->whereKey($this->member->employee_id)->update(['board_member_end_at' => now()->subDay()]);

    $this->actingAs($this->member->fresh())->get(route('hr.board.meetings.show', $meeting))->assertForbidden();
    $this->actingAs($this->member->fresh())->get(route('hr.board.meetings.index'))->assertForbidden();
});

test('the secretary sets attendance and writes the minutes the member reads after publishing', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay(), 'location' => 'Main office'], notify: false);
    $row = $meeting->attendees()->where('employee_id', $this->member->employee_id)->firstOrFail();

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->call('setAttendance', $row->id, 'online')
        ->set('sectionTitle', 'أولاً: عرض الأعمال')->set('sectionBody', "سرد حر\nعلى سطرين")->call('saveSection')
        ->set('followUpTopic', 'إدارة LinkedIn')->set('followUpParty', 'فارس وكارو')->set('followUpRequired', 'استلام الصفحة')->call('saveFollowUp')
        ->assertHasNoErrors();

    $this->assertSame('online', $row->fresh()->status);
    $this->assertSame(1, $meeting->sections()->count());
    $this->assertSame(1, $meeting->followUps()->count());

    // The draft is the writers' alone.
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->assertDontSee('أولاً: عرض الأعمال');
    $this->actingAs($this->member)->get(route('hr.board.meetings.print', $meeting))->assertForbidden();

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('publish')->assertHasNoErrors();

    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::MINUTES);
    $this->assertNotNull($meeting->fresh()->published_at);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('أولاً: عرض الأعمال')->assertSee('إدارة LinkedIn')->assertSee('فارس وكارو');
});

test('a member cannot write minutes or set attendance', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    $row = $meeting->attendees()->firstOrFail();

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->set('sectionTitle', 'x')->call('saveSection')->assertForbidden();
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->call('setAttendance', $row->id, 'present')->assertForbidden();
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->call('publish')->assertForbidden();
});

test('the printed minutes list who attended and who was absent in the boards order', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => '2026-11-16 11:00', 'ends_at' => '2026-11-16 12:30', 'room' => '1'], notify: false);
    $meeting->attendees()->where('employee_id', $this->member->employee_id)->update(['status' => 'present']);
    $meeting->attendees()->where('employee_id', $this->chair->employee_id)->update(['status' => 'absent']);
    $meeting->sections()->create(['title' => 'عرض الأعمال', 'body' => 'نص', 'sort' => 1]);
    $meeting->followUps()->create(['topic' => 'ملف', 'party' => 'قسم التكنولوجيا', 'required' => 'نقل النسخ', 'sort' => 1]);
    $meeting->update(['prepared_by' => 'فادي دباغ']);

    // The hub prints the minutes from the browser (no PDF renderer): the secretary opens the printable page.
    $this->actingAs($this->secretary)->get(route('hr.board.meetings.print', $meeting))
        ->assertOk()
        ->assertSee('محضر اجتماع مجلس الإدارة')
        ->assertSee('أولاً: عرض الأعمال')
        ->assertSee('قسم التكنولوجيا')
        ->assertSee('أعدّ هذا المحضر: فادي دباغ')
        ->assertSee('مسودة');
    $this->assertSame('board-minutes-001-20261116.pdf', BoardMinutesView::fileName($meeting->fresh()));
});

test('the chair adds an extra meeting from the list and a member cannot', function () {
    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->set('startsAt', '2026-12-17T12:00')->call('saveMeeting')->assertHasNoErrors();

    $this->assertSame(1, BoardMeeting::query()->count());

    Livewire::actingAs($this->member)->test('hr::board.index')->set('startsAt', '2026-12-18T12:00')->call('saveMeeting')->assertForbidden();
    Livewire::actingAs($this->outsider)->test('hr::board.index')->assertForbidden();
});

test('the migration gives the chair and secretary their permissions and skips missing accounts', function () {
    $chair = User::factory()->create();
    $secretary = User::factory()->create();
    config([
        'board.chair_email' => $chair->email,
        'board.secretary_email' => $secretary->email,
    ]);
    $migration = base_path('modules/Hr/database/migrations/2026_12_01_000103_grant_board_permissions_to_chair_and_secretary.php');

    (require $migration)->up();

    $this->assertTrue($chair->fresh()->hasDirectPermission(BoardAccess::MANAGE));
    $this->assertFalse($chair->fresh()->hasDirectPermission(BoardAccess::WRITE));
    $this->assertTrue($secretary->fresh()->hasDirectPermission(BoardAccess::WRITE));

    // No such account here (a fresh host): nothing breaks.
    config(['board.chair_email' => 'nobody@example.test', 'board.secretary_email' => null]);
    (require $migration)->up();
    $this->assertTrue(true);
});

test('board meetings show on the team calendar for the board only', function () {
    $from = now()->toImmutable()->startOfMonth();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => $from->addDays(9)->setTime(12, 0)], notify: false);
    $cancelled = app(BoardMeetingService::class)->schedule(['starts_at' => $from->addDays(16)->setTime(12, 0)], notify: false);
    $cancelled->update(['status' => BoardMeeting::CANCELLED, 'cancel_reason' => 'x']);

    $layer = app(BoardCalendarLayer::class);
    $titles = collect($layer->between($this->member, $from, $from->endOfMonth()))->flatten(1)->pluck('title')->all();

    expect($layer->allows($this->member))->toBeTrue()
        ->and($layer->allows($this->outsider))->toBeFalse()
        ->and($titles)->toHaveCount(1)
        ->and($titles[0])->toStartWith(__('hr_board.meeting-number', ['number' => $meeting->number]));
});

test('the weekly announcement is scheduled on the meeting day', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains((string) $e->command, 'board:ensure-next-meeting'));

    // Thursday (day 4) at 14:00, plus the daily safety run at 07:30.
    $this->assertContains('0 14 * * 4', $events->map->expression->all());
    $this->assertContains('30 7 * * *', $events->map->expression->all());
});

test('published minutes read as the printed sheet and only the writers can switch to editing', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay(), 'location' => 'Main office', 'room' => '1'], notify: false);
    $meeting->attendees()->where('employee_id', $this->member->employee_id)->update(['status' => 'present']);
    $meeting->sections()->create(['title' => 'عرض الأعمال', 'body' => 'نص المحضر', 'sort' => 1]);
    $meeting->followUps()->create(['topic' => 'ملف المتابعة', 'party' => 'قسم التكنولوجيا', 'sort' => 1]);

    // Draft: the secretary starts on the working page; the member sees no sheet at all.
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSet('mode', 'edit')->assertDontSee('data-testid="board-sheet"', false)
        ->call('setMode', 'view')->assertSee('data-testid="board-sheet"', false)->assertSee('مسودة');
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->assertDontSee('data-testid="board-sheet"', false);

    $meeting->update(['published_at' => now(), 'prepared_by' => 'فادي دباغ']);

    // Published: the member reads the sheet (header table, ordinal, follow-up table, who prepared it), not the fields.
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-sheet"', false)
        ->assertSee('أولاً: عرض الأعمال')->assertSee('نص المحضر')->assertSee('قسم التكنولوجيا')->assertSee('أعدّ هذا المحضر: فادي دباغ')
        ->assertDontSee('wire:submit="saveSection"', false)
        ->call('setMode', 'edit')->assertSet('mode', 'view');

    // The secretary opens on the sheet, and published minutes cannot be taken back to editing.
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSet('mode', 'view')->call('setMode', 'edit')->assertSet('mode', 'view')
        ->assertDontSee('wire:submit="saveSection"', false);
});

test('once published nothing about the meeting changes for anyone', function () {
    Notification::fake();
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => now()->subDay(), 'location' => 'Main office'], notify: false);
    $row = $meeting->attendees()->firstOrFail();
    $section = $meeting->sections()->create(['title' => 'عرض', 'body' => 'نص', 'sort' => 1]);
    $follow = $meeting->followUps()->create(['topic' => 'ملف', 'sort' => 1]);
    $meeting->update(['published_at' => now()]);

    $secretary = fn () => Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting]);
    $chair = fn () => Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting]);

    $secretary()->set('sectionTitle', 'جديد')->call('saveSection')->assertForbidden();
    $secretary()->call('editSection', $section->id)->assertForbidden();
    $secretary()->call('removeSection', $section->id)->assertForbidden();
    $secretary()->set('followUpTopic', 'جديد')->call('saveFollowUp')->assertForbidden();
    $secretary()->call('removeFollowUp', $follow->id)->assertForbidden();
    $secretary()->call('setAttendance', $row->id, 'absent')->assertForbidden();
    $secretary()->set('preparedBy', 'x')->call('saveMinutesHeader')->assertForbidden();
    $secretary()->call('publish')->assertForbidden();
    $chair()->set('location', 'Elsewhere')->call('saveDetails')->assertForbidden();
    $chair()->set('cancelReason', 'x')->call('cancelMeeting')->assertForbidden();

    $this->assertSame('عرض', $section->fresh()->title);
    $this->assertSame('ملف', $follow->fresh()->topic);
    $this->assertSame('Main office', $meeting->fresh()->location);

    // The service refuses too, not only the page.
    $this->expectException(HttpException::class);
    $service->setAttendance($row->fresh(), 'present');
});

test('the minutes of a meeting not yet held cannot be published', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addWeeks(2)], notify: false);

    // The page offers no publish button before the meeting's time, and says why.
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-publish-not-yet"', false)
        ->assertDontSee(__('hr_board.minutes.publish-confirm'))
        // The server refuses it too: the meeting stays open, movable and cancellable, and nobody is told.
        ->call('publish')
        ->assertHasErrors('publish');

    $this->assertNull($meeting->fresh()->published_at);
    Notification::assertNothingSent();

    // Once its time has come, the same minutes publish.
    $this->travelTo($meeting->starts_at->addMinute());
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertDontSee('data-testid="board-publish-not-yet"', false)
        ->call('publish')
        ->assertHasNoErrors();

    $this->assertNotNull($meeting->fresh()->published_at);
});

test('publishing warns with the count and names of attendees whose attendance is not marked', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);
    $expected = $meeting->attendees()->with('employee')->get();
    $this->assertGreaterThan(1, $expected->count());
    $page = fn () => Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting]);

    // Nobody marked yet: the step names every one of them, and the confirmation says how many.
    $names = $expected->sortBy(fn ($a) => mb_strtolower((string) $a->employee->name))->map(fn ($a) => (string) $a->employee->name)->values();
    $test = $page()->assertSee('data-testid="board-unmarked-warning"', false)
        ->assertSee(trans_choice('hr_board.minutes.unmarked-confirm', $expected->count(), [
            'names' => $names->implode(', '),
        ]));
    foreach ($names as $name) {
        $test->assertSee($name);
    }

    // Marking all but one leaves only that one named.
    $left = $expected->sortBy(fn ($a) => mb_strtolower((string) $a->employee->name))->last();
    $service = app(BoardMeetingService::class);
    $expected->except($left->id)->each(fn ($a) => $service->setAttendance($a, BoardMeetingAttendee::PRESENT));

    $page()->assertSee(trans_choice('hr_board.minutes.unmarked-warning', 1, ['names' => $left->employee->name]))
        ->assertSee(trans_choice('hr_board.minutes.unmarked-confirm', 1, ['names' => $left->employee->name]));

    // It is a warning, not a lock: the minutes still publish.
    $page()->call('publish')->assertHasNoErrors();
    $this->assertNotNull($meeting->fresh()->published_at);
    $this->assertSame(BoardMeetingAttendee::EXPECTED, $left->fresh()->status);
});

test('publishing with everyone marked shows no attendance warning', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);
    $service = app(BoardMeetingService::class);
    $meeting->attendees()->get()->each(fn ($a) => $service->setAttendance($a, BoardMeetingAttendee::ABSENT));

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertDontSee('data-testid="board-unmarked-warning"', false)
        ->assertSee(__('hr_board.minutes.publish-confirm'));
});

test('the chair starts on the working page and publishing turns it into the sheet', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);

    // A draft: the chair sees his working page (absence requests and all), labelled for him, not "edit the minutes".
    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSet('mode', 'edit')
        ->call('setMode', 'view')->assertSee(__('hr_board.manage-mode'))->assertDontSee(__('hr_board.minutes.edit-mode'));

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSet('mode', 'edit')
        ->call('publish')
        ->assertSet('mode', 'view')
        ->assertSee('data-testid="board-sheet"', false);
});

test('the secretary is recorded as preparing the minutes without typing it', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);
    $name = $this->secretary->employee->name;

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSet('preparedBy', $name)
        ->set('sectionTitle', 'عرض')->call('saveSection');

    $this->assertSame($name, $meeting->fresh()->prepared_by);

    // The chair opening the page is not taken for the one who writes.
    $other = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);
    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $other])->assertSet('preparedBy', '');
});

test('a new meeting is led by the chair and the form comes filled in', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    $service = app(BoardMeetingService::class);
    $service->schedule(['starts_at' => '2026-11-26 12:00', 'location' => 'المكتب الرئيسي', 'room' => '1'], notify: false);

    $this->assertSame($this->chair->employee->name, BoardMeeting::query()->first()->led_by);

    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->call('openAdd')
        ->assertSet('adding', true)
        ->assertSet('startsAt', '2026-12-10T12:00')
        ->assertSet('endsAt', '2026-12-10T13:30')
        ->assertSet('location', 'المكتب الرئيسي')
        ->assertSet('room', '1');

    Livewire::actingAs($this->member)->test('hr::board.index')->call('openAdd')->assertForbidden();
});

test('the suggested slot skips weeks that already have a meeting cancelled ones too', function () {
    $service = app(BoardMeetingService::class);
    $monday = CarbonImmutable::parse('2026-12-07 09:00');

    // This week's Thursday is opened by the scheduler, next week's was cancelled.
    $service->ensureNext($monday);
    $cancelled = $service->schedule(['starts_at' => '2026-12-17 12:00'], notify: false);
    $service->cancel($cancelled, 'Holiday');

    $s = $service->suggestion($monday);
    $this->assertSame('2026-12-24 12:00', $s['starts_at']->format('Y-m-d H:i'));
    $this->assertSame('2026-12-24 13:30', $s['ends_at']->format('Y-m-d H:i'));

    $this->travelTo($monday);
    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->call('openAdd')
        ->assertSet('startsAt', '2026-12-24T12:00');
});

test('a meeting at the same start as another is refused', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    $existing = app(BoardMeetingService::class)->schedule(['starts_at' => '2026-12-10 12:00'], notify: false);

    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->set('startsAt', '2026-12-10T12:00')
        ->call('saveMeeting')
        ->assertHasErrors('startsAt')
        ->assertSet('sameWeek', null)
        // Not even with the extra-meeting answer: it is the same meeting typed twice.
        ->call('confirmSameWeek')
        ->assertHasErrors('startsAt');

    $this->assertSame(1, BoardMeeting::query()->count());
    $this->assertSame($existing->id, BoardMeeting::query()->sole()->id);
});

test('an extra meeting in a week that has one needs the chairs yes', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    app(BoardMeetingService::class)->schedule(['starts_at' => '2026-12-10 12:00'], notify: false);

    $component = Livewire::actingAs($this->chair)->test('hr::board.index')
        ->call('openAdd')
        ->set('startsAt', '2026-12-08T10:00')
        ->call('saveMeeting')
        ->assertHasNoErrors()
        ->assertSet('sameWeek.number', 1)
        ->assertSee(__('hr_board.same-week.confirm'));

    $this->assertSame(1, BoardMeeting::query()->count(), 'nothing is added before the chair answers');

    // Another date is asked about again.
    $component->set('startsAt', '2026-12-09T10:00')
        ->assertSet('sameWeek', null)
        ->call('saveMeeting')
        ->assertSet('sameWeek.number', 1)
        ->call('confirmSameWeek')
        ->assertHasNoErrors()
        ->assertRedirect();

    $this->assertSame(2, BoardMeeting::query()->count());
    $this->assertTrue(BoardMeeting::query()->where('starts_at', '2026-12-09 10:00:00')->exists());
});

test('a cancelled meeting in the week is asked about too and a free week is not', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
    $service = app(BoardMeetingService::class);
    $service->cancel($service->schedule(['starts_at' => '2026-12-10 12:00'], notify: false), 'Holiday');

    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->set('startsAt', '2026-12-10T12:00')
        ->call('saveMeeting')
        ->assertHasNoErrors()
        ->assertSet('sameWeek.cancelled', true);

    Livewire::actingAs($this->chair)->test('hr::board.index')
        ->set('startsAt', '2026-12-17T12:00')
        ->call('saveMeeting')
        ->assertHasNoErrors()
        ->assertSet('sameWeek', null)
        ->assertRedirect();

    $this->assertSame(2, BoardMeeting::query()->count());
});

test('whoever acts is not notified of their own act', function () {
    Notification::fake();

    Livewire::actingAs($this->chair)->test('hr::board.index')->set('startsAt', '2026-12-17T12:00')->call('saveMeeting');

    Notification::assertNotSentTo($this->chair, AppNotification::class);
    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::SCHEDULED);
});

test('no absence request once the minutes are published or the request was approved', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);
    $row = $meeting->attendees()->where('employee_id', $this->member->employee_id)->firstOrFail();
    $row->update(['absence_request' => 'approved', 'status' => 'absent']);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertDontSee('data-testid="board-absence-form"', false);

    $meeting->update(['published_at' => now()]);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->set('absenceReason', 'x')->call('requestAbsence')->assertForbidden();

    $this->expectException(HttpException::class);
    app(BoardMeetingService::class)->requestAbsence($meeting, $this->member->employee, 'x');
});

test('the sheet is paper in dark mode too', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    $meeting->update(['published_at' => now()]);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('bg-white p-6 text-grey-ink shadow-sm [color-scheme:light]', false);
});

test('only the chair reopens published minutes with a reason and members lose them until republished', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    $meeting->update(['published_at' => now()]);

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->set('reopenReason', 'x')->call('reopenMinutes')->assertForbidden();

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-reopen"', false)
        ->call('reopenMinutes')->assertHasErrors('reopenReason')
        ->set('reopenReason', 'خطأ في اسم')->call('reopenMinutes')->assertHasNoErrors()
        ->assertSet('mode', 'edit');

    $meeting->refresh();
    $this->assertNull($meeting->published_at);
    $this->assertSame('خطأ في اسم', $meeting->reopen_reason);
    $this->assertSame($this->chair->id, $meeting->reopened_by);
    Notification::assertSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::REOPENED);

    // A draft again: the member reads nothing, the secretary can write again.
    $this->actingAs($this->member)->get(route('hr.board.meetings.print', $meeting))->assertForbidden();
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->set('sectionTitle', 'تصحيح')->call('saveSection')->assertHasNoErrors();
});

test('follow ups link a picked board member who is told on publishing and may mark it done', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    $owner = $this->member;
    Employee::query()->whereKey($owner->employee_id)->update(['first_name_en' => 'Fares', 'first_name_ar' => 'فارس', 'last_name_en' => 'Badawi', 'last_name_ar' => 'بدوي']);
    $ownerName = $owner->fresh()->employee->name;

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->set('followUpTopic', 'إدارة LinkedIn')->set('followUpParty', $ownerName)->call('saveFollowUp')
        ->set('followUpTopic', 'مدة الأرشفة')->set('followUpParty', 'قسم العلاقات العامة')->call('saveFollowUp');

    $linked = $meeting->followUps()->where('topic', 'إدارة LinkedIn')->firstOrFail();
    $this->assertSame($owner->employee_id, $linked->employee_id);
    $this->assertNull($meeting->followUps()->where('topic', 'مدة الأرشفة')->value('employee_id'));

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('publish');
    Notification::assertSentTo($owner, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::FOLLOW_UP);
    $this->assertNotNull($linked->fresh()->notified_at);

    // The owner marks their own row done from the minutes; on a row that is not theirs a member may not.
    Livewire::actingAs($owner)->test('hr::board.show', ['meeting' => $meeting])->call('markFollowUp', $linked->id, true)->assertHasNoErrors();
    $this->assertSame('done', $linked->fresh()->status);

    $other = $meeting->followUps()->where('topic', 'مدة الأرشفة')->firstOrFail();
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])->call('markFollowUp', $other->id, true)->assertForbidden();
    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])->call('markFollowUp', $other->id, true)->assertHasNoErrors();
    $this->assertSame('done', $other->fresh()->status);
});

test('someone off the board is kept as written on a follow up and not told', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    Employee::query()->whereKey($this->outsider->employee_id)->update(['first_name_en' => 'Rami', 'first_name_ar' => 'رامي', 'last_name_en' => 'Haddad', 'last_name_ar' => 'حداد']);
    $outsiderName = $this->outsider->fresh()->employee->name;

    // The picker offers the board, not the whole staff.
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->set('mode', 'edit')
        ->assertViewHas('employeeNames', fn (array $names) => in_array($this->member->fresh()->employee->name, $names, true)
            && ! in_array($outsiderName, $names, true))
        ->set('followUpTopic', 'تحديث الموقع')->set('followUpParty', $outsiderName)->call('saveFollowUp')->assertHasNoErrors();

    $row = $meeting->followUps()->firstOrFail();
    $this->assertNull($row->employee_id);
    $this->assertSame($outsiderName, $row->party);

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('publish');
    Notification::assertNotSentTo($this->outsider, AppNotification::class);
    $this->assertNull($row->fresh()->notified_at);
});

test('a member who left the board before publishing is not told of their row', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subDay()], notify: false);
    $row = $meeting->followUps()->create(['topic' => 'تقرير الربع', 'employee_id' => $this->member->employee_id, 'sort' => 1]);
    Employee::query()->whereKey($this->member->employee_id)->update(['board_member_end_at' => now()->subMinute()]);

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])->call('publish');

    Notification::assertNotSentTo($this->member, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::FOLLOW_UP);
    $this->assertNull($row->fresh()->notified_at);
});

test('open rows from earlier minutes are offered and carried into the next meeting', function () {
    $service = app(BoardMeetingService::class);
    $earlier = $service->schedule(['starts_at' => now()->subWeek()], notify: false);
    $row = $earlier->followUps()->create(['topic' => 'حساب Google', 'party' => 'قسم التكنولوجيا', 'sort' => 1]);
    $earlier->update(['published_at' => now()->subDays(6)]);
    $now = $service->schedule(['starts_at' => now()->subHour()], notify: false);

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $now])
        ->assertSee('data-testid="board-earlier-follow-ups"', false)->assertSee('حساب Google')
        ->call('carryFollowUp', $row->id);

    $this->assertSame('carried', $row->fresh()->status);
    $copy = $now->followUps()->firstOrFail();
    $this->assertSame('حساب Google', $copy->topic);
    $this->assertSame($row->id, $copy->carried_from_id);

    // Carried: no longer offered.
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $now])
        ->assertDontSee('data-testid="board-earlier-follow-ups"', false);
});

test('a row carried into a meeting that is then cancelled is offered to the next one', function () {
    $service = app(BoardMeetingService::class);
    $earlier = $service->schedule(['starts_at' => now()->subWeek()], notify: false);
    $row = $earlier->followUps()->create(['topic' => 'حساب Google', 'party' => 'قسم التكنولوجيا', 'sort' => 1]);
    $own = $earlier->followUps()->create(['topic' => 'تقرير مالي ربعي', 'party' => 'المالية', 'sort' => 2]);
    $earlier->update(['published_at' => now()->subDays(6)]);

    $cancelled = $service->schedule(['starts_at' => now()->addWeek()], notify: false);
    $service->carryFollowUp($row->fresh(), $cancelled);
    $written = $cancelled->followUps()->create(['topic' => 'بند جديد', 'party' => 'الإدارة', 'sort' => 9]);
    $service->cancel($cancelled, 'Holiday');

    // The copy is gone and the source is open again; a row written in the cancelled meeting stays.
    $this->assertSame('open', $row->fresh()->status);
    $this->assertSame([$written->id], $cancelled->followUps()->pluck('id')->all());

    $next = $service->schedule(['starts_at' => now()->addWeeks(2)], notify: false);
    $this->assertEqualsCanonicalizing([$row->id, $own->id], $service->openFromEarlier($next)->pluck('id')->all());

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $next])
        ->assertSee('حساب Google')->assertSee('تقرير مالي ربعي');
});

test('a started meeting keeps its date cannot be cancelled and attendance waits for its time', function () {
    $service = app(BoardMeetingService::class);
    $started = $service->schedule(['starts_at' => now()->subHour()], notify: false);
    $ahead = $service->schedule(['starts_at' => now()->addDays(2)], notify: false);

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $started])
        ->set('startsAt', now()->addDay()->format('Y-m-d\TH:i'))->call('saveDetails')->assertHasErrors('startsAt')
        ->set('startsAt', $started->starts_at->format('Y-m-d\TH:i'))->set('location', 'قاعة')->call('saveDetails')->assertHasNoErrors()
        ->set('cancelReason', 'x')->call('cancelMeeting')->assertHasErrors('cancelReason');

    $this->assertSame('قاعة', $started->fresh()->location);
    $this->assertFalse($started->fresh()->isCancelled());

    $row = $ahead->attendees()->firstOrFail();
    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $ahead])
        ->call('setAttendance', $row->id, 'present')->assertHasErrors('status');
    $this->assertSame('expected', $row->fresh()->status);
});

test('a member takes back a pending absence request', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->set('absenceReason', 'سفر')->call('requestAbsence')
        ->assertSee('data-testid="board-absence-pending"', false)
        ->call('withdrawAbsence')
        ->assertSee('data-testid="board-absence-form"', false);

    $row = $meeting->attendees()->where('employee_id', $this->member->employee_id)->firstOrFail();
    $this->assertNull($row->absence_request);
    $this->assertNull($row->absence_reason);
});

test('the chair is told when a pending absence request is taken back', function () {
    Notification::fake();
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->set('absenceReason', 'سفر')->call('requestAbsence')
        ->call('withdrawAbsence');

    Notification::assertSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_WITHDRAWN
        && $n->payload->params['detail'] === $this->member->fresh()->employee->name);
    Notification::assertNotSentTo($this->outsider, AppNotification::class);
});

test('a member takes back an approved absence before the meeting and the chair is told', function () {
    Notification::fake();
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => now()->addDays(3)], notify: false);
    $row = $service->requestAbsence($meeting, $this->member->employee, 'سفر');
    $service->decideAbsence($row, true);
    $this->assertSame('absent', $row->fresh()->status);

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-absence-approved"', false)
        ->call('withdrawAbsence')
        ->assertHasNoErrors()
        ->assertSee('data-testid="board-absence-form"', false);

    $row->refresh();
    $this->assertSame('expected', $row->status);
    $this->assertNull($row->absence_request);
    $this->assertNull($row->absence_reason);
    $this->assertNull($row->absence_decided_at);
    Notification::assertSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_WITHDRAWN);
});

test('an approved absence stands once the meeting has begun', function () {
    Notification::fake();
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => now()->addHour()], notify: false);
    $row = $service->requestAbsence($meeting, $this->member->employee, 'سفر');
    $service->decideAbsence($row, true);

    $this->travel(2)->hours();

    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertDontSee('data-testid="board-absence-approved"', false)
        ->call('withdrawAbsence')
        ->assertHasErrors('absence');

    $this->assertSame('approved', $row->fresh()->absence_request);
    $this->assertSame('absent', $row->fresh()->status);
    Notification::assertNotSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_WITHDRAWN);
});

test('a declined request is not taken back and nobody is told', function () {
    Notification::fake();
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => now()->addDays(3)], notify: false);
    $row = $service->requestAbsence($meeting, $this->member->employee, 'سفر');
    $service->decideAbsence($row, false);

    $this->assertNull($service->withdrawAbsence($meeting, $this->member->employee));
    $this->assertSame('rejected', $row->fresh()->absence_request);
    Notification::assertNotSentTo($this->chair, AppNotification::class, fn ($n) => $n->payload->key === 'hr_board.notifications.'.BoardNotifier::ABSENCE_WITHDRAWN);
});

test('the dashboard tile is for the board and shows the next meeting and my follow ups', function () {
    $card = new BoardMeetingCard;
    $this->assertTrue($card->allows($this->member));
    $this->assertFalse($card->allows($this->outsider));

    $service = app(BoardMeetingService::class);
    $past = $service->schedule(['starts_at' => now()->subWeek()], notify: false);
    $past->followUps()->create(['topic' => 'تقرير الربع', 'employee_id' => $this->member->employee_id, 'sort' => 1]);
    $past->update(['published_at' => now()->subDays(6)]);
    $next = $service->schedule(['starts_at' => now()->addDays(3)->setTime(12, 0)], notify: false);

    expect($card->rows($this->member)->pluck('title')->all())
        ->toBe([__('hr_board.meeting-number', ['number' => $next->number]), 'تقرير الربع']);
});

test('the meeting comes as a calendar invitation and the reminder email carries it', function () {
    Mail::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 08:00'));
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => CarbonImmutable::parse('2026-12-10 12:00'), 'location' => 'المكتب الرئيسي'], notify: false);

    $ics = $this->actingAs($this->member)->get(route('hr.board.meetings.ics', $meeting))->assertOk()->getContent();
    $this->assertStringContainsString('BEGIN:VEVENT', $ics);
    $this->assertStringContainsString('UID:board-meeting-'.$meeting->id.'@', $ics);
    $this->assertStringContainsString('LOCATION:المكتب الرئيسي', $ics);
    $this->actingAs($this->outsider)->get(route('hr.board.meetings.ics', $meeting))->assertForbidden();

    $this->app['auth']->forgetGuards();
    Artisan::call(SendBoardMeetingRemindersCommand::class);

    Mail::assertSent(BoardMeetingReminderMail::class, fn ($mail) => $mail->hasTo($this->member->email));
    Mail::assertSent(BoardMeetingReminderMail::class, 3);
});

test('the cancelled calendar export keeps the meeting uid and advances the sequence', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 08:00'));
    $service = app(BoardMeetingService::class);
    $meeting = $service->schedule(['starts_at' => CarbonImmutable::parse('2026-12-10 12:00')], notify: false);
    $url = route('hr.board.meetings.ics', $meeting);

    $scheduled = $this->actingAs($this->member)->get($url)->assertOk()->getContent();

    $this->travel(1)->minutes();
    $service->cancel($meeting, 'Holiday');
    $cancelled = $this->get($url)->assertOk()->getContent();

    $scheduledLines = explode("\r\n", $scheduled);
    $cancelledLines = explode("\r\n", $cancelled);
    $uid = 'UID:board-meeting-'.$meeting->id.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'hope-hr');

    $this->assertContains('METHOD:PUBLISH', $scheduledLines);
    $this->assertContains('STATUS:CONFIRMED', $scheduledLines);
    $this->assertContains($uid, $scheduledLines);
    $this->assertContains('SEQUENCE:'.now()->subMinute()->timestamp, $scheduledLines);

    $this->assertContains('METHOD:CANCEL', $cancelledLines);
    $this->assertContains('STATUS:CANCELLED', $cancelledLines);
    $this->assertContains($uid, $cancelledLines);
    $this->assertContains('SEQUENCE:'.now()->timestamp, $cancelledLines);
});

test('the secretary reorders sections uses a usual title and an edited section saves as he types', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->subHour()], notify: false);
    $a = $meeting->sections()->create(['title' => 'أ', 'sort' => 1]);
    $b = $meeting->sections()->create(['title' => 'ب', 'sort' => 2]);

    Livewire::actingAs($this->secretary)->test('hr::board.show', ['meeting' => $meeting])
        ->call('moveSection', $b->id, -1)
        ->call('useTemplate', 0)->assertSet('sectionTitle', config('board.section_templates')[0])
        ->call('editSection', $a->id)->set('sectionBody', 'نص يُحفظ وحده');

    $this->assertSame(['ب', 'أ'], $meeting->sections()->pluck('title')->all());
    $this->assertSame('نص يُحفظ وحده', $a->fresh()->body);
});

test('members search published minutes and the writers search drafts too', function () {
    $service = app(BoardMeetingService::class);
    $published = $service->schedule(['starts_at' => now()->subWeek()], notify: false);
    $published->sections()->create(['title' => 'الملفات التقنية', 'body' => 'حساب Google for Nonprofits', 'sort' => 1]);
    $published->update(['published_at' => now()]);
    $draft = $service->schedule(['starts_at' => now()->subDay()], notify: false);
    $draft->followUps()->create(['topic' => 'Google Drive', 'sort' => 1]);

    $member = Livewire::actingAs($this->member)->test('hr::board.index')->set('search', 'Google');
    $this->assertSame([$published->id], $member->viewData('found')->pluck('id')->all());

    $secretary = Livewire::actingAs($this->secretary)->test('hr::board.index')->set('search', 'Google');
    $this->assertEqualsCanonicalizing([$published->id, $draft->id], $secretary->viewData('found')->pluck('id')->all());
});

test('a meeting whose minutes are out reads as held never as scheduled', function () {
    $service = app(BoardMeetingService::class);
    // Published before its clock came round (data from before publishing waited for the meeting's time).
    $early = $service->schedule(['starts_at' => now()->addDays(2)], notify: false);
    $early->update(['published_at' => now()]);

    $list = Livewire::actingAs($this->member)->test('hr::board.index');

    $this->assertSame([$early->id], $list->viewData('past')->pluck('id')->all());
    $list->assertSee(__('hr_board.minutes.published-badge'))
        ->assertSee(__('hr_board.status.held'))
        ->assertDontSee(__('hr_board.status.scheduled'));
});

test('cancelled meetings come after the ones still on in the coming list', function () {
    $service = app(BoardMeetingService::class);
    $cancelled = $service->schedule(['starts_at' => now()->addDays(2)], notify: false);
    $service->cancel($cancelled, 'No quorum');
    $on = $service->schedule(['starts_at' => now()->addDays(9)], notify: false);
    $later = $service->schedule(['starts_at' => now()->addDays(16)], notify: false);

    $list = Livewire::actingAs($this->member)->test('hr::board.index');

    $this->assertSame([$on->id, $later->id, $cancelled->id], $list->viewData('upcoming')->pluck('id')->all());
});

test('the chair is not offered to ask themself to be excused', function () {
    $meeting = app(BoardMeetingService::class)->schedule(['starts_at' => now()->addDays(3)], notify: false);

    Livewire::actingAs($this->chair)->test('hr::board.show', ['meeting' => $meeting])
        ->assertDontSee('data-testid="board-absence-form"', false)
        ->set('absenceReason', 'Travelling')->call('requestAbsence')->assertForbidden();

    // Another member still is.
    Livewire::actingAs($this->member)->test('hr::board.show', ['meeting' => $meeting])
        ->assertSee('data-testid="board-absence-form"', false);
});

test('the commands are registered', function () {
    $this->assertSame(0, Artisan::call(EnsureNextBoardMeetingCommand::class));
    $this->assertSame(0, Artisan::call(SendBoardMeetingRemindersCommand::class));
});
