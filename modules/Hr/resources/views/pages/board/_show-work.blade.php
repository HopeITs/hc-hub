{{-- The working page's first half: the meeting itself, who is coming, and open rows from earlier minutes. Drawn inside hr::board.show. --}}
@use('Modules\Hr\Models\BoardMeetingAttendee')
@if ($meeting->isCancelled())
    <div class="rounded-panel border-2 border-dashed border-panel-border p-5" data-testid="board-cancelled">
        <x-ui.tone-badge tone="critical" icon="x-mark">{{ __('hr_board.status.cancelled') }}</x-ui.tone-badge>
        <p class="mt-2">{{ $meeting->cancel_reason }}</p>
        @if ($canManage && ! $started)
            <x-button variant="quiet" class="mt-3" wire:click="restoreMeeting">{{ __('hr_board.cancel.restore') }}</x-button>
        @endif
    </div>
@endif

@if ($meeting->reopened_at && ! $meeting->isPublished() && ($canWrite || $canManage))
    <x-ui.panel class="p-4" data-testid="board-reopened">
        <x-ui.tone-badge tone="warn" icon="clock">{{ __('hr_board.reopen.badge') }}</x-ui.tone-badge>
        <p class="mt-2 text-sm">{{ __('hr_board.reopen.when', ['date' => $meeting->reopened_at->translatedFormat('j F Y H:i')]) }} {{ $meeting->reopen_reason }}</p>
    </x-ui.panel>
@endif

{{-- 1. The meeting: shown to all; the chair edits it. --}}
<x-ui.panel class="flex flex-col gap-4 p-5" aria-labelledby="board-details-title">
    <h2 id="board-details-title" class="font-semibold">{{ __('hr_board.details') }}</h2>
    @if ($canManage)
        <form wire:submit="saveDetails" class="flex flex-col gap-4">
            <div class="grid gap-4 @lg:grid-cols-2">
                {{-- A meeting that has begun keeps its date. --}}
                <x-ui.form-input type="datetime-local" :label="__('hr_board.fields.starts-at')" required wire:model="startsAt" :disabled="$started"
                                 :help="$started ? __('hr_board.locks.started-date') : null" />
                <x-ui.form-input type="datetime-local" :label="__('hr_board.fields.ends-at')" wire:model="endsAt" />
                <x-ui.form-input :label="__('hr_board.fields.location')" wire:model="location" />
                <x-ui.form-input :label="__('hr_board.fields.room')" wire:model="room" />
                <x-ui.form-input class="@lg:col-span-2" :label="__('hr_board.fields.led-by')" wire:model="ledBy" />
            </div>
            <x-ui.form-textarea :label="__('hr_board.fields.purpose')" rows="2" wire:model="purpose" />
            @unless ($started)
                <p class="text-sm {{ $muted }}">{{ __('hr_board.move-tells') }}</p>
            @endunless
            <div>
                <x-button variant="primary" type="submit">{{ __('hr_board.save') }}</x-button>
            </div>
        </form>

        @if (! $meeting->isCancelled() && ! $started)
            <form wire:submit="cancelMeeting" class="flex flex-col gap-3 border-t border-panel-border pt-4">
                <x-ui.form-textarea :label="__('hr_board.cancel.reason')" required rows="2" wire:model="cancelReason" />
                <div>
                    <x-button variant="danger" type="submit">{{ __('hr_board.cancel.action') }}</x-button>
                </div>
            </form>
        @endif
    @else
        <dl class="grid gap-3 @lg:grid-cols-2">
            @foreach ([
                'location' => $meeting->location,
                'room' => $meeting->room,
                'led-by' => $meeting->led_by,
                'ends-at' => $meeting->ends_at?->format('H:i'),
                'purpose' => $meeting->purpose,
            ] as $key => $value)
                @if ($value)
                    <div>
                        <dt class="text-sm {{ $muted }}">{{ __('hr_board.fields.'.$key) }}</dt>
                        <dd>{{ $value }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
    @endif
</x-ui.panel>

{{-- 2. Who is coming. A member asks to miss it (and may take it back); the chair answers; the secretary records it from the meeting's time. --}}
<x-ui.panel class="flex flex-col gap-3 p-5" aria-labelledby="board-attendance-title">
    <h2 id="board-attendance-title" class="font-semibold">{{ __('hr_board.attendance.title') }}</h2>

    @if ($mayAskAbsence && $meeting->isUpcoming() && ! $meeting->isPublished()
        && ! in_array($mine?->absence_request, [BoardMeetingAttendee::REQUEST_PENDING, BoardMeetingAttendee::REQUEST_APPROVED], true))
        <form wire:submit="requestAbsence" class="flex flex-col gap-3 rounded-panel border border-panel-border p-4" data-testid="board-absence-form">
            <x-ui.form-textarea :label="__('hr_board.absence.ask')" :help="__('hr_board.absence.reason')" rows="2" wire:model="absenceReason" />
            <div>
                <x-button variant="quiet" type="submit">{{ __('hr_board.absence.send') }}</x-button>
            </div>
        </form>
    @elseif ($mine?->absence_request === BoardMeetingAttendee::REQUEST_PENDING)
        <div class="flex flex-wrap items-center gap-3 rounded-panel border border-panel-border p-4" data-testid="board-absence-pending">
            <x-ui.tone-badge tone="neutral" icon="clock">{{ __('hr_board.absence.waiting') }}</x-ui.tone-badge>
            <span class="text-sm {{ $muted }}">{{ $mine->absence_reason }}</span>
            <x-button variant="ghost" size="sm" wire:click="withdrawAbsence">{{ __('hr_board.absence.withdraw') }}</x-button>
        </div>
    @elseif ($mine?->absence_request === BoardMeetingAttendee::REQUEST_APPROVED && $meeting->isUpcoming() && ! $meeting->isPublished())
        <div class="flex flex-wrap items-center gap-3 rounded-panel border border-panel-border p-4" data-testid="board-absence-approved">
            <x-ui.tone-badge tone="good" icon="check">{{ __('hr_board.absence.approved') }}</x-ui.tone-badge>
            <span class="text-sm {{ $muted }}">{{ $mine->absence_reason }}</span>
            <x-button variant="ghost" size="sm" wire:click="withdrawAbsence" wire:confirm="{{ __('hr_board.absence.take-back-confirm') }}">{{ __('hr_board.absence.take-back') }}</x-button>
        </div>
    @endif
    @error('absence')
        <p class="text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
    @enderror

    @if ($canWrite && ! $started)
        <p class="text-sm {{ $muted }}">{{ __('hr_board.locks.attendance-before-start') }}</p>
    @endif

    <ul class="divide-y divide-panel-border">
        @foreach ($attendees as $attendee)
            @php
                [$tone, $icon] = $attendanceTone[$attendee->status] ?? ['neutral', 'clock'];
            @endphp
            <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="att-{{ $attendee->id }}">
                <div>
                    <p class="font-semibold">{{ $attendee->employee?->name }}</p>
                    @if ($attendee->absence_reason && ($canManage || $canWrite || $attendee->employee_id === $me->employee_id))
                        <p class="text-sm {{ $muted }}">{{ $attendee->absence_reason }}</p>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($attendee->absence_request === BoardMeetingAttendee::REQUEST_PENDING)
                        <x-ui.tone-badge tone="warn" icon="clock">{{ __('hr_board.absence.pending') }}</x-ui.tone-badge>
                        @if ($canManage)
                            <x-button variant="primary" size="sm" wire:click="decideAbsence({{ $attendee->id }}, true)">{{ __('hr_board.absence.approve') }}</x-button>
                            <x-button variant="quiet" size="sm" wire:click="decideAbsence({{ $attendee->id }}, false)">{{ __('hr_board.absence.reject') }}</x-button>
                        @endif
                    @endif
                    @if ($canWrite && $started)
                        <select wire:change="setAttendance({{ $attendee->id }}, $event.target.value)" aria-label="{{ __('hr_board.attendance.set') }}"
                                class="rounded-lg border border-secondary-light bg-white px-2 py-1 text-sm dark:border-line-strong dark:bg-surface-2">
                            @foreach (BoardMeetingAttendee::STATUSES as $status)
                                <option value="{{ $status }}" @selected($attendee->status === $status)>{{ __('hr_board.attendance.'.$status) }}</option>
                            @endforeach
                        </select>
                    @else
                        <x-ui.tone-badge :tone="$tone" :icon="$icon">{{ __('hr_board.attendance.'.$attendee->status) }}</x-ui.tone-badge>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
</x-ui.panel>

{{-- Open rows from earlier minutes: the secretary closes them or carries them into this meeting's table. --}}
@if ($earlier->isNotEmpty())
    <x-ui.panel class="flex flex-col gap-3 border-2 border-primary p-5" aria-labelledby="board-earlier-title" data-testid="board-earlier-follow-ups">
        <div>
            <h2 id="board-earlier-title" class="font-semibold">{{ __('hr_board.follow.earlier-title') }}</h2>
            <p class="mt-1 text-sm {{ $muted }}">{{ __('hr_board.follow.earlier-help') }}</p>
        </div>
        <ul class="divide-y divide-panel-border">
            @foreach ($earlier as $row)
                <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="earlier-{{ $row->id }}">
                    <div class="min-w-0">
                        <p class="font-semibold">{{ $row->topic }}</p>
                        <p class="text-sm {{ $muted }}">
                            {{ __('hr_board.meeting-number', ['number' => $row->meeting->number]) }} · {{ $row->party ?: '—' }}@if ($row->required) · {{ $row->required }}@endif
                        </p>
                    </div>
                    <div class="flex gap-2">
                        <x-button variant="quiet" size="sm" wire:click="markFollowUp({{ $row->id }}, true)">{{ __('hr_board.follow.mark-done') }}</x-button>
                        <x-button variant="primary" size="sm" wire:click="carryFollowUp({{ $row->id }})">{{ __('hr_board.follow.carry') }}</x-button>
                    </div>
                </li>
            @endforeach
        </ul>
    </x-ui.panel>
@endif
