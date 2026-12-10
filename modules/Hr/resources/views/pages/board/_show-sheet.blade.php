{{-- The board meeting read as a sheet: an imported meeting's signed original, or the minutes as they print. Drawn inside hr::board.show. --}}
@use('Modules\Hr\Models\BoardMeetingFollowUp')
@if ($meeting->isArchive())
    {{-- Minutes from before the system: the signed original, shown as it is. --}}
    <section class="mx-auto flex w-full max-w-4xl flex-col gap-3" data-testid="board-archive">
        <x-ui.panel class="flex flex-wrap items-center gap-3 p-4">
            <x-ui.tone-badge tone="good" icon="check">{{ __('hr_board.status.held') }}</x-ui.tone-badge>
            <x-ui.tone-badge tone="neutral" icon="inbox">{{ __('hr_board.archive.badge') }}</x-ui.tone-badge>
            <span class="text-sm {{ $muted }}">
                {{ $meeting->starts_at->translatedFormat('l j F Y') }}
                @if ($meeting->starts_at->format('H:i') !== '00:00')
                    · <bdi dir="ltr" class="tabular-nums">{{ $meeting->starts_at->format('H:i') }}@if ($meeting->ends_at) – {{ $meeting->ends_at->format('H:i') }}@endif</bdi>
                @endif
                @if ($meeting->location) · {{ $meeting->location }}@endif
                @if ($meeting->led_by) · {{ __('hr_board.fields.led-by') }}: {{ $meeting->led_by }}@endif
            </span>
        </x-ui.panel>

        @if ($archiveIsPdf)
            <iframe src="{{ route('hr.board.meetings.archive', $meeting->id) }}" title="{{ $title }}"
                    class="h-[80vh] min-h-[32rem] w-full rounded-panel border border-panel-border bg-white"></iframe>
        @else
            <div class="rounded-panel border border-panel-border bg-white p-6 text-grey-ink [color-scheme:light] sm:p-10" dir="rtl">
                <p class="mb-4 text-sm">{{ __('hr_board.archive.word-note') }}</p>
                <div class="whitespace-pre-line leading-relaxed">{{ $meeting->archive_text ?: '—' }}</div>
            </div>
        @endif

        @if ($canRemoveArchive)
            <div class="flex justify-end">
                <x-button variant="danger" size="sm" icon="trash" wire:click="removeArchive" wire:confirm="{{ __('hr_board.archive.remove-confirm') }}">{{ __('hr_board.archive.remove') }}</x-button>
            </div>
        @endif
    </section>
@else
    {{-- Paper, in light and dark alike: white page, dark ink (never the theme's colours). --}}
    <div class="mx-auto w-full max-w-3xl rounded-panel border border-panel-border bg-white p-6 text-grey-ink shadow-sm [color-scheme:light] sm:p-10" data-testid="board-sheet" dir="rtl">
        @include('hr::print.board.minutes-sheet', $sheet)
    </div>

    {{-- Where each follow-up stands now: not part of the signed sheet, so it lives beside it. --}}
    @if ($meeting->isPublished() && $followUps->isNotEmpty())
        <x-ui.panel class="mx-auto flex w-full max-w-3xl flex-col gap-3 p-5" aria-labelledby="board-track-title" data-testid="board-follow-track">
            <h2 id="board-track-title" class="font-semibold">{{ __('hr_board.follow.track-title') }}</h2>
            <ul class="divide-y divide-panel-border">
                @foreach ($followUps as $row)
                    @php
                        [$tone, $icon] = $followTone[$row->status] ?? ['warn', 'clock'];
                    @endphp
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="track-{{ $row->id }}">
                        <div class="min-w-0">
                            <p class="font-semibold">{{ $row->topic }}</p>
                            <p class="text-sm {{ $muted }}">{{ $row->party ?: '—' }}@if ($row->required) · {{ $row->required }}@endif</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <x-ui.tone-badge :tone="$tone" :icon="$icon">{{ __('hr_board.follow.status.'.$row->status) }}</x-ui.tone-badge>
                            @if ($row->status !== BoardMeetingFollowUp::CARRIED && $mayTick($row))
                                @if ($row->isOpen())
                                    <x-button variant="quiet" size="sm" wire:click="markFollowUp({{ $row->id }}, true)">{{ __('hr_board.follow.mark-done') }}</x-button>
                                @else
                                    <x-button variant="ghost" size="sm" wire:click="markFollowUp({{ $row->id }}, false)">{{ __('hr_board.follow.reopen') }}</x-button>
                                @endif
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-ui.panel>
    @endif

    {{-- The chair alone may take published minutes back to correct them; the reason is kept. --}}
    @if ($canReopen)
        <form wire:submit="reopenMinutes" class="mx-auto flex w-full max-w-3xl flex-col gap-3 rounded-panel border border-dashed border-panel-border p-5" data-testid="board-reopen">
            <div>
                <h2 class="font-semibold">{{ __('hr_board.reopen.title') }}</h2>
                <p class="mt-1 text-sm {{ $muted }}">{{ __('hr_board.reopen.help') }}</p>
            </div>
            <x-ui.form-textarea :label="__('hr_board.reopen.reason')" required rows="2" wire:model="reopenReason" />
            <div>
                <x-button variant="quiet" type="submit" wire:confirm="{{ __('hr_board.reopen.confirm') }}">{{ __('hr_board.reopen.action') }}</x-button>
            </div>
        </form>
    @endif
@endif
