<?php

use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Models\BoardMeetingAttendee;
use Modules\Hr\Models\BoardMeetingFollowUp;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardArchiveImporter;
use Modules\Hr\Support\Board\BoardMeetingService;
use Modules\Hr\Support\Board\BoardMinutesView;

/*
 * One board meeting. Everyone on the board sees the date, who is expected
 * and (once published) the minutes; a member may ask to miss it. The chair
 * moves or cancels it and decides those requests; the secretary keeps
 * attendance, writes the minutes (free narrative sections and the follow-up
 * table) and publishes them. Published minutes are final until the chair
 * reopens them, saying why.
 */
new #[Layout('layouts::desk'), Title('hr_board.title')] class extends Component {
    #[Locked]
    public int $meetingId;

    public string $startsAt = '';

    public string $endsAt = '';

    public string $location = '';

    public string $room = '';

    public string $purpose = '';

    public string $ledBy = '';

    public string $cancelReason = '';

    /** A member's own request to be excused. */
    public string $absenceReason = '';

    public ?int $sectionId = null;

    public string $sectionTitle = '';

    public string $sectionBody = '';

    public ?int $followUpId = null;

    public string $followUpTopic = '';

    public string $followUpRequired = '';

    public string $followUpParty = '';

    public string $preparedBy = '';

    public bool $sendEmail = false;

    /** Why the chair takes published minutes back (kept on the meeting). */
    public string $reopenReason = '';

    /** 'view' reads the minutes as the printed sheet; 'edit' is the working page (the chair and the secretary only). */
    public string $mode = 'view';

    public function mount(BoardMeeting $meeting): void
    {
        $user = $this->user();
        abort_unless($this->access()->canView($user), 403);

        $this->meetingId = $meeting->id;
        $this->service()->syncAttendees($meeting);
        $this->fillDetails($meeting);

        $worksOnIt = $this->access()->canWrite($user) || $this->access()->canManage($user);

        // The chair and the secretary start on the working page until the minutes are published; then everyone reads the sheet.
        $this->mode = $worksOnIt && ! $meeting->isPublished() ? 'edit' : 'view';

        // The secretary writing from their own account is the one who prepares the minutes: their name, not typed.
        if ($this->preparedBy === '' && $this->access()->canWrite($user)) {
            $this->preparedBy = (string) $user->employee?->name;
        }
    }

    /** Switch between the printed sheet and the working page. Only those who work on the meeting may edit. */
    public function setMode(string $mode): void
    {
        $user = $this->user();

        $this->mode = $mode === 'edit' && ! $this->meeting()->isPublished()
            && ($this->access()->canWrite($user) || $this->access()->canManage($user))
            ? 'edit'
            : 'view';
    }

    public function saveDetails(): void
    {
        $this->authorizeManage();

        $this->validate([
            'startsAt' => ['required', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
            'location' => ['nullable', 'string', 'max:255'],
            'room' => ['nullable', 'string', 'max:60'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'ledBy' => ['nullable', 'string', 'max:255'],
        ]);

        $this->service()->update($this->meeting(), [
            'starts_at' => CarbonImmutable::parse($this->startsAt),
            'ends_at' => $this->endsAt !== '' ? CarbonImmutable::parse($this->endsAt) : null,
            'location' => $this->location !== '' ? $this->location : null,
            'room' => $this->room !== '' ? $this->room : null,
            'purpose' => $this->purpose !== '' ? $this->purpose : null,
            'led_by' => $this->ledBy !== '' ? $this->ledBy : null,
        ]);

        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    public function cancelMeeting(): void
    {
        $this->authorizeManage();

        $this->validate(['cancelReason' => ['required', 'string', 'max:2000']], [], ['cancelReason' => __('hr_board.cancel.reason')]);

        $this->service()->cancel($this->meeting(), $this->cancelReason);
        $this->cancelReason = '';
        Flux::toast(variant: 'success', text: __('hr_board.cancel.done'));
    }

    public function restoreMeeting(): void
    {
        $this->authorizeManage();

        $this->service()->restore($this->meeting());
        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    /**
     * A member asks the chair to excuse them (self only; the meeting must
     * still be ahead). The chair records their own absence like anyone else's.
     */
    public function requestAbsence(): void
    {
        $user = $this->user();
        $meeting = $this->meeting();

        abort_unless($this->mayAskAbsence($user) && $user->employee !== null && $meeting->isUpcoming() && ! $meeting->isPublished(), 403);

        $this->validate(['absenceReason' => ['required', 'string', 'max:2000']], [], ['absenceReason' => __('hr_board.absence.reason')]);

        $this->service()->requestAbsence($meeting, $user->employee, $this->absenceReason);
        $this->absenceReason = '';
        Flux::toast(variant: 'success', text: __('hr_board.absence.sent'));
    }

    public function decideAbsence(int $attendeeId, bool $approve): void
    {
        $this->authorizeManage();

        $this->service()->decideAbsence($this->attendee($attendeeId), $approve);
        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    public function setAttendance(int $attendeeId, string $status): void
    {
        $this->authorizeWrite();
        $this->claimPreparer();

        $this->service()->setAttendance($this->attendee($attendeeId), $status);
    }

    public function saveSection(): void
    {
        $this->authorizeWrite();
        $this->claimPreparer();

        $this->validate([
            'sectionTitle' => ['required', 'string', 'max:255'],
            'sectionBody' => ['nullable', 'string', 'max:60000'],
        ], [], ['sectionTitle' => __('hr_board.minutes.section-title'), 'sectionBody' => __('hr_board.minutes.section-body')]);

        $meeting = $this->meeting();

        if ($this->sectionId !== null) {
            $meeting->sections()->findOrFail($this->sectionId)->update(['title' => $this->sectionTitle, 'body' => $this->sectionBody]);
        } else {
            $meeting->sections()->create([
                'title' => $this->sectionTitle,
                'body' => $this->sectionBody,
                'sort' => ((int) $meeting->sections()->max('sort')) + 1,
            ]);
        }

        $this->reset(['sectionId', 'sectionTitle', 'sectionBody']);
        $this->dispatch('board-section-saved');
        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    public function editSection(int $id): void
    {
        $this->authorizeWrite();

        $section = $this->meeting()->sections()->findOrFail($id);
        $this->sectionId = $section->id;
        $this->sectionTitle = $section->title;
        $this->sectionBody = (string) $section->body;
    }

    public function removeSection(int $id): void
    {
        $this->authorizeWrite();

        $this->meeting()->sections()->whereKey($id)->delete();
        $this->reset(['sectionId', 'sectionTitle', 'sectionBody']);
    }

    /** While the secretary types into a section already saved, the text is kept as it goes. */
    public function updatedSectionBody(): void
    {
        if ($this->sectionId === null) {
            return;
        }

        $this->authorizeWrite();

        $this->meeting()->sections()->whereKey($this->sectionId)->update(['body' => $this->sectionBody]);
    }

    /** Moves a section up (-1) or down (1); the sheet numbers them in this order. */
    public function moveSection(int $id, int $step): void
    {
        $this->authorizeWrite();

        $sections = $this->meeting()->sections()->get()->values();
        $at = $sections->search(fn ($section): bool => $section->id === $id);

        if ($at === false) {
            return;
        }

        $to = $at + ($step < 0 ? -1 : 1);

        if ($to < 0 || $to >= $sections->count()) {
            return;
        }

        $order = $sections->all();
        [$order[$at], $order[$to]] = [$order[$to], $order[$at]];

        foreach (array_values($order) as $position => $section) {
            $section->update(['sort' => $position + 1]);
        }
    }

    /** Fills the section title with one of the usual ones (config board.section_templates). */
    public function useTemplate(int $index): void
    {
        $this->authorizeWrite();

        $this->sectionTitle = (string) (config('board.section_templates')[$index] ?? $this->sectionTitle);
    }

    public function saveFollowUp(): void
    {
        $this->authorizeWrite();
        $this->claimPreparer();

        $this->validate([
            'followUpTopic' => ['required', 'string', 'max:255'],
            'followUpRequired' => ['nullable', 'string', 'max:2000'],
            'followUpParty' => ['nullable', 'string', 'max:255'],
        ], [], [
            'followUpTopic' => __('hr_board.minutes.follow-topic'),
            'followUpRequired' => __('hr_board.minutes.follow-required'),
            'followUpParty' => __('hr_board.minutes.follow-party'),
        ]);

        $meeting = $this->meeting();
        $party = trim($this->followUpParty);
        $fields = [
            'topic' => $this->followUpTopic,
            'required' => $this->followUpRequired !== '' ? $this->followUpRequired : null,
            'party' => $party !== '' ? $party : null,
            // A name picked from the list is that board member (told when the minutes come out); anything else is kept as written.
            'employee_id' => $party !== '' ? $this->employeeNamed($party) : null,
        ];

        if ($this->followUpId !== null) {
            $meeting->followUps()->findOrFail($this->followUpId)->update($fields);
        } else {
            $meeting->followUps()->create($fields + ['sort' => ((int) $meeting->followUps()->max('sort')) + 1]);
        }

        $this->reset(['followUpId', 'followUpTopic', 'followUpRequired', 'followUpParty']);
        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    public function editFollowUp(int $id): void
    {
        $this->authorizeWrite();

        $row = $this->meeting()->followUps()->findOrFail($id);
        $this->followUpId = $row->id;
        $this->followUpTopic = $row->topic;
        $this->followUpRequired = (string) $row->required;
        $this->followUpParty = (string) $row->party;
    }

    public function removeFollowUp(int $id): void
    {
        $this->authorizeWrite();

        $this->meeting()->followUps()->whereKey($id)->delete();
        $this->reset(['followUpId', 'followUpTopic', 'followUpRequired', 'followUpParty']);
    }

    /** Who prepared the minutes, as it prints at the foot of the sheet. */
    public function saveMinutesHeader(): void
    {
        $this->authorizeWrite();

        $this->validate(['preparedBy' => ['nullable', 'string', 'max:255']]);

        $this->meeting()->update(['prepared_by' => $this->preparedBy !== '' ? $this->preparedBy : null]);
        Flux::toast(variant: 'success', text: __('hr_board.saved'));
    }

    /** A member takes back their absence request: a pending one, or an approved one before the meeting. */
    public function withdrawAbsence(): void
    {
        $user = $this->user();
        abort_unless($this->access()->isMember($user) && $user->employee !== null, 403);

        $was = $this->service()->withdrawAbsence($this->meeting(), $user->employee);

        if ($was !== null) {
            Flux::toast(variant: 'success', text: __($was === BoardMeetingAttendee::REQUEST_APPROVED ? 'hr_board.absence.taken-back' : 'hr_board.absence.withdrawn'));
        }
    }

    /** The chair alone takes published minutes back to a draft, saying why. */
    public function reopenMinutes(): void
    {
        abort_unless($this->access()->canManage($this->user()), 403);

        $this->validate(['reopenReason' => ['required', 'string', 'max:2000']], [], ['reopenReason' => __('hr_board.reopen.reason')]);

        $this->service()->reopen($this->meeting(), $this->user(), $this->reopenReason);
        $this->reopenReason = '';
        $this->mode = 'edit';
        Flux::toast(variant: 'success', text: __('hr_board.reopen.done'));
    }

    /** Done / open again: the secretary, the chair, or the person the row waits on. */
    public function markFollowUp(int $id, bool $done): void
    {
        $row = BoardMeetingFollowUp::query()->findOrFail($id);
        $user = $this->user();

        abort_unless(
            $this->access()->canWrite($user) || $this->access()->canManage($user)
                || ($row->employee_id !== null && $row->employee_id === $user->employee_id),
            403,
        );

        $this->service()->setFollowUpDone($row, $user, $done);
    }

    /** Brings an open row from an earlier meeting into this meeting's table. */
    public function carryFollowUp(int $id): void
    {
        $this->authorizeWrite();

        $this->service()->carryFollowUp(BoardMeetingFollowUp::query()->findOrFail($id), $this->meeting());
        Flux::toast(variant: 'success', text: __('hr_board.follow.carried'));
    }

    /** A wrongly imported old meeting goes, with its file; the system's own meetings are never deleted. */
    public function removeArchive(): void
    {
        abort_unless($this->access()->canWrite($this->user()), 403);

        app(BoardArchiveImporter::class)->remove($this->meeting());
        Flux::toast(variant: 'success', text: __('hr_board.archive.removed'));
        $this->redirectRoute('hr.board.meetings.index', navigate: true);
    }

    public function publish(): void
    {
        $this->authorizeWrite();

        $meeting = $this->meeting();
        abort_if($meeting->isCancelled(), 403);

        $this->service()->publish($meeting, $this->user(), $this->sendEmail);
        // Published is final: the page turns into the sheet at once.
        $this->mode = 'view';
        Flux::toast(variant: 'success', text: $this->sendEmail ? __('hr_board.minutes.published-emailed') : __('hr_board.minutes.published'));
        $this->sendEmail = false;
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $meeting = $this->meeting();
        $user = $this->user();
        $access = $this->access();
        $seeDraft = $access->canSeeDraft($user);
        $attendees = $meeting->attendees()->with('employee')->get()
            ->sortBy(fn (BoardMeetingAttendee $attendee): string => mb_strtolower((string) $attendee->employee?->name))->values();

        $minutesVisible = $meeting->isPublished() || $seeDraft;
        // Published minutes are final: nobody edits them (or the meeting) afterwards.
        $canEdit = ! $meeting->isPublished() && ($access->canWrite($user) || $access->canManage($user));
        $sheetMode = ! $meeting->isCancelled() && $minutesVisible && $this->mode === 'view';
        $writing = $canEdit && $access->canWrite($user);

        // Whoever is still "expected" when the minutes go out stays so for good: the publish step says who, by name.
        $unmarked = $attendees->where('status', BoardMeetingAttendee::EXPECTED)
            ->map(fn (BoardMeetingAttendee $attendee): string => (string) $attendee->employee?->name)->values();
        $unmarkedNames = $unmarked->implode(app()->getLocale() === 'ar' ? '، ' : ', ');

        return [
            'unmarkedWarning' => $unmarked->isEmpty() ? null
                : trans_choice('hr_board.minutes.unmarked-warning', $unmarked->count(), ['names' => $unmarkedNames]),
            'publishConfirm' => $unmarked->isEmpty() ? __('hr_board.minutes.publish-confirm')
                : trans_choice('hr_board.minutes.unmarked-confirm', $unmarked->count(), ['names' => $unmarkedNames]),
            'sheetMode' => $sheetMode,
            'editLabel' => $access->canWrite($user) ? __('hr_board.minutes.edit-mode') : __('hr_board.manage-mode'),
            // Old minutes are their own signed file, not the system's sheet.
            'sheet' => $sheetMode && ! $meeting->isArchive() ? BoardMinutesView::data($meeting) : null,
            'archiveIsPdf' => $meeting->isArchive() && str_ends_with(strtolower((string) $meeting->archive_path), '.pdf'),
            'canRemoveArchive' => $meeting->isArchive() && $access->canWrite($user),
            'canEdit' => $canEdit,
            'meeting' => $meeting,
            'attendees' => $attendees,
            'mine' => $attendees->firstWhere('employee_id', $user->employee_id),
            'me' => $user,
            'canManage' => ! $meeting->isPublished() && $access->canManage($user),
            'canWrite' => ! $meeting->isPublished() && $access->canWrite($user),
            'mayAskAbsence' => $this->mayAskAbsence($user),
            'minutesVisible' => $minutesVisible,
            'sections' => $meeting->sections()->get(),
            'followUps' => $meeting->followUps()->with('employee')->get(),
            // What the secretary closes or carries forward while writing this meeting's minutes.
            'earlier' => $writing ? $this->service()->openFromEarlier($meeting) : collect(),
            'employeeNames' => $writing && $this->mode === 'edit' ? $this->employeeNames() : [],
            'canReopen' => $meeting->isPublished() && ! $meeting->isArchive() && $access->canManage($user),
            'canTrack' => $access->canWrite($user) || $access->canManage($user),
            'templates' => (array) config('board.section_templates', []),
        ];
    }

    /**
     * Current board members' names, for the follow-up's "person or body" list.
     * Only the board: a follow-up row is read on the minutes, which nobody else can open.
     *
     * @return array<int, string>
     */
    private function employeeNames(): array
    {
        return $this->access()->currentMembers()->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => (string) $employee->name])
            ->filter()->sort()->all();
    }

    /** The one current board member with exactly this name; two people sharing it link nobody (kept as written). */
    private function employeeNamed(string $name): ?int
    {
        $ids = array_keys($this->employeeNames(), $name, true);

        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    private function fillDetails(BoardMeeting $meeting): void
    {
        $this->startsAt = $meeting->starts_at->format('Y-m-d\TH:i');
        $this->endsAt = $meeting->ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->location = (string) $meeting->location;
        $this->room = (string) $meeting->room;
        $this->purpose = (string) $meeting->purpose;
        $this->ledBy = (string) $meeting->led_by;
        $this->preparedBy = (string) $meeting->prepared_by;
    }

    /** A member who is not the chair: the chair is the one who answers these requests. */
    private function mayAskAbsence(User $user): bool
    {
        return $this->access()->isMember($user) && ! $this->access()->canManage($user);
    }

    private function meeting(): BoardMeeting
    {
        return BoardMeeting::query()->findOrFail($this->meetingId);
    }

    private function attendee(int $id): BoardMeetingAttendee
    {
        return BoardMeetingAttendee::query()->where('board_meeting_id', $this->meetingId)->findOrFail($id);
    }

    /** The chair's actions: their permission, and never once the minutes are published. */
    private function authorizeManage(): void
    {
        abort_unless($this->access()->canManage($this->user()), 403);
        $this->mustBeOpen();
    }

    /** The secretary's actions: their permission, and never once the minutes are published. */
    private function authorizeWrite(): void
    {
        abort_unless($this->access()->canWrite($this->user()), 403);
        $this->mustBeOpen();
    }

    /** The first thing the secretary writes records them as the one who prepares the minutes. */
    private function claimPreparer(): void
    {
        $meeting = $this->meeting();
        $name = (string) $this->user()->employee?->name;

        if (blank($meeting->prepared_by) && $name !== '') {
            $meeting->update(['prepared_by' => $name]);
            $this->preparedBy = $name;
        }
    }

    /** Publishing closes the meeting: its details, attendance and minutes are not changed afterwards. */
    private function mustBeOpen(): void
    {
        abort_if($this->meeting()->isPublished(), 403);
    }

    private function access(): BoardAccess
    {
        return app(BoardAccess::class);
    }

    private function service(): BoardMeetingService
    {
        return app(BoardMeetingService::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $title = __('hr_board.meeting-number', ['number' => $meeting->number]);
    $started = $meeting->hasStarted();
    $attendanceTone = [
        BoardMeetingAttendee::EXPECTED => ['neutral', 'clock'],
        BoardMeetingAttendee::PRESENT => ['good', 'check'],
        BoardMeetingAttendee::ONLINE => ['good', 'check'],
        BoardMeetingAttendee::ABSENT => ['critical', 'x-mark'],
    ];
    $followTone = [
        BoardMeetingFollowUp::OPEN => ['warn', 'clock'],
        BoardMeetingFollowUp::DONE => ['good', 'check'],
        BoardMeetingFollowUp::CARRIED => ['neutral', 'arrow-uturn-left'],
    ];
    // Who may tick a follow-up row: the secretary, the chair, or the person it waits on.
    $mayTick = fn (BoardMeetingFollowUp $row): bool => $canTrack || ($row->employee_id !== null && $row->employee_id === $me->employee_id);
@endphp

<section class="@container flex flex-col gap-5" data-hr-board-meeting="{{ $meeting->id }}">
    <x-ui.detail-header
        :back="route('hr.board.meetings.index')"
        :breadcrumbs="[
            ['label' => __('hr_board.title'), 'url' => route('hr.board.meetings.index')],
            ['label' => $title],
        ]"
        :title="$title"
        :subtitle="$meeting->starts_at->translatedFormat('l j F Y').' · '.$meeting->starts_at->format('H:i')"
    >
        <x-slot:actions>
            @if ($canEdit && $minutesVisible && ! $meeting->isCancelled())
                @if ($sheetMode)
                    <x-button variant="quiet" size="sm" icon="pencil-square" wire:click="setMode('edit')">{{ $editLabel }}</x-button>
                @else
                    <x-button variant="quiet" size="sm" icon="document-text" wire:click="setMode('view')">{{ __('hr_board.minutes.view-mode') }}</x-button>
                @endif
            @endif
            @if ($meeting->isArchive())
                <x-button variant="quiet" :wire:navigate="false" size="sm" icon="arrow-down-tray" :href="route('hr.board.meetings.archive', ['meeting' => $meeting->id, 'download' => 1])">{{ __('hr_board.archive.download') }}</x-button>
            @elseif ($minutesVisible && ! $meeting->isCancelled())
                <x-button variant="quiet" :wire:navigate="false" size="sm" icon="printer" :href="route('hr.board.meetings.print', $meeting->id)" target="_blank">{{ __('hr_board.minutes.print') }}</x-button>
            @endif
            @if ($meeting->isUpcoming())
                <x-button :wire:navigate="false" variant="ghost" size="sm" icon="calendar" :href="route('hr.board.meetings.ics', $meeting->id)">{{ __('hr_board.add-to-calendar') }}</x-button>
            @endif
        </x-slot:actions>
    </x-ui.detail-header>

    @if ($sheetMode)
        @include('hr::pages.board._show-sheet')
    @else
        @include('hr::pages.board._show-work')
        @include('hr::pages.board._show-minutes')
    @endif
</section>
