<?php

use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardMeetingService;

/*
 * The board's meetings: the ones coming up first, the earlier ones below.
 * The chair adds an extra meeting (when decisions cannot wait) from here;
 * the usual weekly one is opened by the scheduler (board:ensure-next).
 * Who may open it is BoardAccess: members, the chair and the secretary.
 */
new #[Layout('layouts::desk'), Title('hr_board.title')] class extends Component {
    public bool $adding = false;

    /** Words looked for in the minutes (sections, follow-up rows, purpose). */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $startsAt = '';

    public string $endsAt = '';

    public string $location = '';

    public string $room = '';

    public string $purpose = '';

    /**
     * The week of the chosen date already has a meeting: the chair is asked
     * once whether this one is an extra (urgent) meeting before it is added.
     *
     * @var array{number: int, date: string, cancelled: bool}|null
     */
    public ?array $sameWeek = null;

    /** The chair said yes to an extra meeting in that week. */
    public bool $sameWeekConfirmed = false;

    public function mount(): void
    {
        abort_unless(app(BoardAccess::class)->canView($this->user()), 403);

        // The calendar's click-a-day menu: ?new=1&date=Y-m-d opens the form on that day.
        if (request()->boolean('new') && app(BoardAccess::class)->canManage($this->user())) {
            $this->openAdd();

            $date = request()->string('date')->toString();

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                $this->startsAt = $date.substr($this->startsAt, 10);
                $this->endsAt = $date.substr($this->endsAt, 10);
            }
        }
    }

    /** An old meeting was brought in: the lists are drawn again on the next render. */
    #[On('board-archive-imported')]
    public function refreshLists(): void {}

    /** Opens the form with what the chair would type anyway: the next usual slot and the last meeting's place. */
    public function openAdd(): void
    {
        $this->authorizeManage();

        $suggestion = app(BoardMeetingService::class)->suggestion();
        $this->startsAt = $suggestion['starts_at']->format('Y-m-d\TH:i');
        $this->endsAt = $suggestion['ends_at']->format('Y-m-d\TH:i');
        $this->location = (string) $suggestion['location'];
        $this->room = (string) $suggestion['room'];
        $this->purpose = '';
        $this->resetSameWeek();
        $this->resetValidation();
        $this->adding = true;
    }

    /** Another date is another question: the earlier yes was for that week only. */
    public function updatedStartsAt(): void
    {
        $this->resetSameWeek();
    }

    /** "Yes, add it as an extra meeting." */
    public function confirmSameWeek(): void
    {
        $this->sameWeekConfirmed = true;
        $this->saveMeeting();
    }

    public function saveMeeting(): void
    {
        $this->authorizeManage();

        $this->validate([
            'startsAt' => ['required', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
            'location' => ['nullable', 'string', 'max:255'],
            'room' => ['nullable', 'string', 'max:60'],
            'purpose' => ['nullable', 'string', 'max:2000'],
        ]);

        $service = app(BoardMeetingService::class);
        $startsAt = CarbonImmutable::parse($this->startsAt);

        // Two meetings at the same minute are one meeting typed twice.
        $taken = $service->meetingStartingAt($startsAt);

        if ($taken !== null) {
            $this->resetSameWeek();

            throw ValidationException::withMessages([
                'startsAt' => __('hr_board.same-start', ['number' => $taken->number]),
            ]);
        }

        // An extra meeting in a week that has one is possible, but only once the chair says so.
        $other = $this->sameWeekConfirmed ? null : $service->meetingInWeek($startsAt);

        if ($other !== null) {
            $this->sameWeek = [
                'number' => $other->number,
                'date' => $other->starts_at->translatedFormat('l j F Y H:i'),
                'cancelled' => $other->isCancelled(),
            ];

            return;
        }

        $meeting = $service->schedule([
            'starts_at' => $startsAt,
            'ends_at' => $this->endsAt !== '' ? CarbonImmutable::parse($this->endsAt) : null,
            'location' => $this->location !== '' ? $this->location : null,
            'room' => $this->room !== '' ? $this->room : null,
            'purpose' => $this->purpose !== '' ? $this->purpose : null,
        ], $this->user());

        $this->reset(['adding', 'startsAt', 'endsAt', 'location', 'room', 'purpose', 'sameWeek', 'sameWeekConfirmed']);
        Flux::toast(variant: 'success', text: __('hr_board.saved'));

        $this->redirectRoute('hr.board.meetings.show', ['meeting' => $meeting->id], navigate: true);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        $access = app(BoardAccess::class);
        $user = $this->user();
        $seeDraft = $access->canSeeDraft($user);

        // "Coming up" until it starts; one that has started, or whose minutes are out, is "earlier".
        // The meetings still on lead; a cancelled one stays listed (with its reason) after them.
        $upcoming = BoardMeeting::query()->where('starts_at', '>=', now())->whereNull('published_at')
            ->orderByRaw('case when status = ? then 1 else 0 end', [BoardMeeting::CANCELLED])
            ->orderBy('starts_at')->get();

        $past = BoardMeeting::query()
            ->where(fn ($query) => $query->where('starts_at', '<', now())->orWhereNotNull('published_at'))
            ->orderByDesc('starts_at')->limit(50)->get();

        $found = null;
        $term = trim($this->search);

        if (mb_strlen($term) >= 2) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

            $found = BoardMeeting::query()
                // Members search what they may read: published minutes. The chair and the secretary search drafts too.
                ->when(! $seeDraft, fn ($query) => $query->whereNotNull('published_at'))
                ->where(fn ($query) => $query->where('purpose', 'like', $like)
                    ->orWhere('archive_text', 'like', $like)
                    ->orWhereHas('sections', fn ($section) => $section->where('title', 'like', $like)->orWhere('body', 'like', $like))
                    ->orWhereHas('followUps', fn ($row) => $row->where('topic', 'like', $like)->orWhere('required', 'like', $like)->orWhere('party', 'like', $like)))
                ->orderByDesc('starts_at')->limit(30)->get();
        }

        return [
            'found' => $found,
            'upcoming' => $upcoming,
            'past' => $past,
            'canManage' => $access->canManage($user),
            'seeDraft' => $seeDraft,
            'canImport' => $access->canWrite($user),
        ];
    }

    private function resetSameWeek(): void
    {
        $this->sameWeek = null;
        $this->sameWeekConfirmed = false;
    }

    private function authorizeManage(): void
    {
        abort_unless(app(BoardAccess::class)->canManage($this->user()), 403);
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
    // Minutes that are out (published, or brought in from the archive) mean the meeting was held, whatever its clock says.
    $state = fn (BoardMeeting $meeting): array => match (true) {
        $meeting->isCancelled() => ['critical', 'x-mark', __('hr_board.status.cancelled')],
        $meeting->hasStarted() || $meeting->isPublished() || $meeting->isArchive() => ['good', 'check', __('hr_board.status.held')],
        default => ['active', 'clock', __('hr_board.status.scheduled')],
    };
@endphp

<x-desk.register class="@container" heading-id="hr-board-heading" :title="__('hr_board.title')" :count="$upcoming->count() + $past->count()" data-hr-board>
    <x-slot:search>
        <x-desk.register-search :label="__('hr_board.search.label')" :placeholder="__('hr_board.search.placeholder')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    @if ($canManage)
        <x-slot:actions>
            <x-ui.button tone="primary" size="sm" icon="plus" wire:click="openAdd" data-test="board-add">{{ __('hr_board.add-meeting') }}</x-ui.button>
        </x-slot:actions>
    @endif

    <p class="mb-4 text-sm {{ $muted }}">{{ __('hr_board.lead') }}</p>

    @if ($canManage && $adding)
        <x-ui.panel class="mb-6 p-4">
            <form wire:submit="saveMeeting" class="grid gap-4" data-testid="board-new-meeting">
                <div>
                    <h2 class="font-semibold">{{ __('hr_board.add-meeting') }}</h2>
                    <p class="mt-1 text-sm {{ $muted }}">{{ __('hr_board.add-meeting-help') }}</p>
                </div>
                <div class="grid gap-4 @lg:grid-cols-2">
                    <x-ui.form-input type="datetime-local" :label="__('hr_board.fields.starts-at')" required wire:model.live="startsAt" />
                    <x-ui.form-input type="datetime-local" :label="__('hr_board.fields.ends-at')" wire:model="endsAt" />
                    <x-ui.form-input :label="__('hr_board.fields.location')" wire:model="location" maxlength="255" />
                    <x-ui.form-input :label="__('hr_board.fields.room')" wire:model="room" maxlength="60" />
                </div>
                <x-ui.form-textarea :label="__('hr_board.fields.purpose')" wire:model="purpose" rows="2" maxlength="2000" />

                @if ($sameWeek)
                    <div class="grid gap-3 rounded-panel border border-panel-border p-4" role="alert" data-testid="board-same-week">
                        <p class="font-semibold">{{ __('hr_board.same-week.title') }}</p>
                        <p class="text-sm {{ $muted }}">
                            {{ __($sameWeek['cancelled'] ? 'hr_board.same-week.body-cancelled' : 'hr_board.same-week.body', ['number' => $sameWeek['number'], 'date' => $sameWeek['date']]) }}
                            {{ __('hr_board.same-week.ask') }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button tone="primary" size="sm" wire:click="confirmSameWeek">{{ __('hr_board.same-week.confirm') }}</x-ui.button>
                            <x-ui.button size="sm" wire:click="$set('sameWeek', null)">{{ __('hr_board.same-week.change') }}</x-ui.button>
                        </div>
                    </div>
                @endif

                <div class="flex flex-wrap gap-2">
                    @unless ($sameWeek)
                        <x-ui.button tone="primary" size="sm" type="submit">{{ __('hr_board.save') }}</x-ui.button>
                    @endunless
                    <x-ui.button tone="ghost" size="sm" wire:click="$set('adding', false)">{{ __('hr_board.close') }}</x-ui.button>
                </div>
            </form>
        </x-ui.panel>
    @endif

    @if ($canImport)
        <div class="mb-6">
            <livewire:hr::board.archive-import />
        </div>
    @endif

    @if ($found !== null)
        <section class="mb-6 grid gap-3" aria-labelledby="board-found-title" data-testid="board-search-results">
            <h2 id="board-found-title" class="font-semibold">{{ __('hr_board.search.results', ['count' => $found->count()]) }}</h2>
            @forelse ($found as $meeting)
                <a href="{{ route('hr.board.meetings.show', $meeting->id) }}" wire:navigate wire:key="found-{{ $meeting->id }}">
                    <x-ui.panel class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-secondary-soft/40 dark:hover:bg-surface-2">
                        <span class="font-semibold">{{ __('hr_board.meeting-number', ['number' => $meeting->number]) }}</span>
                        <span class="text-sm {{ $muted }}"><bdi>{{ $meeting->starts_at->translatedFormat('l j F Y') }}</bdi></span>
                    </x-ui.panel>
                </a>
            @empty
                <x-ui.empty-state icon="magnifying-glass" :heading="__('hr_board.search.none')" />
            @endforelse
        </section>
    @endif

    <section class="mb-6 grid gap-3" aria-labelledby="board-upcoming-title">
        <h2 id="board-upcoming-title" class="font-semibold">{{ __('hr_board.upcoming') }}</h2>
        @forelse ($upcoming as $meeting)
            @php
                [$tone, $icon, $label] = $state($meeting);
            @endphp
            <a href="{{ route('hr.board.meetings.show', $meeting->id) }}" wire:navigate wire:key="up-{{ $meeting->id }}">
                <x-ui.panel class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-secondary-soft/40 dark:hover:bg-surface-2">
                    <div class="min-w-0">
                        <p class="font-semibold">{{ __('hr_board.meeting-number', ['number' => $meeting->number]) }}</p>
                        <p class="text-sm {{ $muted }}"><bdi>{{ $meeting->starts_at->translatedFormat('l j F Y') }} · {{ $meeting->starts_at->format('H:i') }}</bdi></p>
                        @if ($meeting->isCancelled() && $meeting->cancel_reason)
                            <p class="text-sm {{ $muted }}" dir="auto">{{ $meeting->cancel_reason }}</p>
                        @endif
                    </div>
                    <x-ui.tone-badge :tone="$tone" :icon="$icon">{{ $label }}</x-ui.tone-badge>
                </x-ui.panel>
            </a>
        @empty
            <x-ui.panel class="p-4 text-sm {{ $muted }}">{{ __('hr_board.none-upcoming') }}</x-ui.panel>
        @endforelse
    </section>

    <section class="grid gap-3" aria-labelledby="board-past-title">
        <h2 id="board-past-title" class="font-semibold">{{ __('hr_board.earlier') }}</h2>
        @forelse ($past as $meeting)
            @php
                [$tone, $icon, $label] = $state($meeting);
            @endphp
            <a href="{{ route('hr.board.meetings.show', $meeting->id) }}" wire:navigate wire:key="past-{{ $meeting->id }}">
                <x-ui.panel class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-secondary-soft/40 dark:hover:bg-surface-2">
                    <div class="min-w-0">
                        <p class="font-semibold">{{ __('hr_board.meeting-number', ['number' => $meeting->number]) }}</p>
                        <p class="text-sm {{ $muted }}"><bdi>{{ $meeting->starts_at->translatedFormat('l j F Y') }}</bdi></p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($meeting->isArchive())
                            <x-ui.tone-badge tone="neutral" icon="inbox">{{ __('hr_board.archive.badge') }}</x-ui.tone-badge>
                        @elseif ($meeting->isPublished())
                            <x-ui.tone-badge tone="good" icon="check">{{ __('hr_board.minutes.published-badge') }}</x-ui.tone-badge>
                        @elseif ($seeDraft && ! $meeting->isCancelled())
                            <x-ui.tone-badge tone="warn" icon="clock">{{ __('hr_board.minutes.no-minutes') }}</x-ui.tone-badge>
                        @endif
                        <x-ui.tone-badge :tone="$tone" :icon="$icon">{{ $label }}</x-ui.tone-badge>
                    </div>
                </x-ui.panel>
            </a>
        @empty
            <x-ui.panel class="p-4 text-sm {{ $muted }}">{{ __('hr_board.none-earlier') }}</x-ui.panel>
        @endforelse
    </section>
</x-desk.register>
