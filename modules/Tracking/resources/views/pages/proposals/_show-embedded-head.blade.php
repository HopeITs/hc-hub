{{--
    The head of a proposal embedded in a project's Story: name, numbers and dates, then the
    proposal's own actions (_show-actions). Compact mode keeps the name for screen readers only
    and leads with the way to the whole proposal page, so _show-actions keeps 1 secondary slot.
--}}
<header @class(['flex flex-col gap-3 @3xl/detail:flex-row @3xl/detail:items-start @3xl/detail:justify-between', '@3xl/detail:justify-end' => $compact]) data-embedded-proposal-head>
    <div @class(['min-w-0', 'sr-only' => $compact])>
        <h4 class="text-xl font-bold leading-tight text-secondary-dark dark:text-ink" dir="auto">
            {{ $this->proposal->name }}
            @if (app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'proposal', $this->proposal->id))
                <span class="inline-block size-2.5 rounded-full bg-primary align-middle dark:bg-ink" data-unread-dot title="{{ __('notifications.has_unread') }}"><span class="sr-only">{{ __('notifications.has_unread') }}</span></span>
            @endif
        </h4>
        <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs {{ $mutedText }}">
            @if ($this->proposal->isPayroll())
                <x-ui.enum-badge :case="$this->proposal->kind" :aria-label="__('proposals.payroll_kind_badge')" data-test="payroll-kind-chip" />
            @endif
            <x-ui.project-number :number="$this->proposal->internal_project_number" kind="internal" label />
            <span class="tabular-nums">{{ __('proposals.planned_range', ['begin' => $this->proposal->planned_date_begin?->translatedFormat(__('formats.date')), 'end' => $this->proposal->planned_date_end?->translatedFormat(__('formats.date'))]) }}</span>
        </p>
    </div>
    @if ($compact)
        {{-- The way to the whole proposal (Logical Framework and every tab) sits up here, not
             under the readings where it was missed (AP-1 UAT). --}}
        <div class="flex flex-wrap items-center gap-2">
            <a class="dk-btn dk-sm" href="{{ route('proposals.show', $this->proposal) }}" wire:navigate data-open-proposal-page>{{ __('proposals.open_proposal_page') }}<x-desk.icon name="arrow" class="dk-flip" /></a>
            @include('tracking::pages.proposals._show-actions', ['secondarySlots' => 1])
        </div>
    @else
        @include('tracking::pages.proposals._show-actions', ['secondarySlots' => 2])
    @endif
</header>
