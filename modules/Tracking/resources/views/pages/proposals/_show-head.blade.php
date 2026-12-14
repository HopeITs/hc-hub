{{--
    The head of proposals/show: breadcrumb, status, the unread dot while the
    proposal has unread notifications, one primary button for the next step
    and a More actions menu (BuildsProposalHead::headActions).
--}}
@php
    $headActions = $this->headActions;
    $primaryAction = collect($headActions)->firstWhere('primary', true);
    $menuActions = array_values(array_filter($headActions, fn (array $action): bool => ! $action['primary']));
    // The data-test names the old action buttons carried, so existing tests keep finding them.
    $testHooks = [
        'move' => 'open-status-modal', 'approve' => 'open-approve-modal', 'reject' => 'open-status-modal',
        'edit' => 'open-details-modal', 'change-request' => 'request-change-button', 'change-open' => 'open-change-request',
        'agreement' => 'record-agreement-button', 'hold' => 'open-hold-modal', 'off-hold' => 'open-off-hold-modal',
        'extend' => 'open-extension-modal', 'final' => 'open-final-report-modal', 'note' => 'add-negotiation-note',
        'correct' => 'open-correct-status-modal', 'grant-dates' => 'open-grant-dates-modal',
    ];
    $hookFor = fn (array $action): string => $action['disabled'] ? 'head-disabled-'.$action['key'] : ($testHooks[$action['key']] ?? 'head-action-'.$action['key']);
@endphp

<header class="pp-head" data-test="proposal-head">
    <nav class="pp-crumb" aria-label="{{ __('proposals.page.breadcrumb') }}">
        <a href="{{ route('proposals.index') }}" wire:navigate.hover data-detail-back>{{ __('common.proposals') }}</a>
        <span aria-hidden="true">/</span>
        <span class="sr-only">{{ __('common.internal_project_number') }}</span>
        <x-ui.project-number :number="$this->proposal->internal_project_number" kind="internal" />
        <span @class(['pp-pill', 'pp-pill-red' => ! $this->proposal->isOnHold() && $this->proposal->status !== \Modules\Tracking\Enums\ProposalStatus::Rejected, 'pp-pill-solid' => $this->proposal->status === \Modules\Tracking\Enums\ProposalStatus::Rejected]) data-test="proposal-status">
            <span class="pp-dot" aria-hidden="true"></span>{{ $this->proposal->statusLabel() }}
        </span>
        @if ($this->proposal->isPayroll())
            <span class="pp-pill pp-pill-ink" data-test="payroll-kind-chip">{{ $this->proposal->kind->label() }}</span>
        @endif
        @if (app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'proposal', $this->proposal->id))
            <span class="inline-block size-2.5 rounded-full bg-primary align-middle dark:bg-ink" data-unread-dot title="{{ __('notifications.has_unread') }}"><span class="sr-only">{{ __('notifications.has_unread') }}</span></span>
        @endif
    </nav>

    <h1 class="sr-only">{{ $this->proposal->name }}</h1>

    {{-- One primary button for the next step; every other action in the shared More menu
         (Flux dropdown: arrows, Esc and focus back on the trigger come built in). --}}
    <div class="pp-head-actions">
        @if ($primaryAction !== null)
            <x-button variant="primary" wire:click="{{ $primaryAction['call'] }}" :disabled="$primaryAction['disabled']" :title="$primaryAction['why']" data-test="{{ $hookFor($primaryAction) }}">{{ $primaryAction['label'] }}</x-button>
        @endif

        @if ($menuActions !== [])
            <x-ui.action-menu :label="__('proposals.page.more_actions')" data-test="head-more">
                @foreach ($menuActions as $action)
                    <flux:menu.item wire:click="{{ $action['call'] }}" :disabled="$action['disabled']" :title="$action['why']" data-test="{{ $hookFor($action) }}">
                        <span class="flex min-w-0 flex-col items-start">
                            <span>{{ $action['label'] }}</span>
                            @if ($action['why'])
                                <span class="text-xs font-normal text-secondary-medium dark:text-ink-muted">{{ $action['why'] }}</span>
                            @endif
                        </span>
                    </flux:menu.item>
                @endforeach
            </x-ui.action-menu>
        @endif
    </div>
</header>
