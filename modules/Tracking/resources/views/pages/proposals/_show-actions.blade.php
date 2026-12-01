{{--
    The proposal's own actions in the Story's embedded head: the status and phase, then at most
    1 primary and 2 secondary buttons, every other action in the shared More menu. The list keeps
    the exact conditions the buttons had; only where an action shows changed. $secondarySlots
    (default 2) lets the compact head, which already shows "Open proposal page", keep one.
--}}
@php
    $proposal = $this->proposal;
    $id = $proposal->id;
    $user = auth()->user();
    $mayUpdate = $user?->can('update', $proposal) === true;
    $headButtons = [];

    $offer = function (string $key, string $label, string $icon, string $call, string $test, bool $primary = false) use (&$headButtons): void {
        $headButtons[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'call' => $call, 'test' => $test, 'primary' => $primary];
    };

    if ($mayUpdate) {
        // Y-09: an approved proposal changes only through a change request, never a direct edit.
        if (! $proposal->status->isApprovedByDonor()) {
            $offer('edit', __('proposals.edit_details'), 'pencil-square', "openEditModal({$id})", 'open-details-modal');
        }

        if ($user->can('approve', $proposal) && $proposal->canBeApproved()) {
            $offer('approve', __('proposals.approve_proposal'), 'check-badge', "openApproveModal({$id})", 'open-approve-modal', true);
        }

        if ($proposal->transitionTargets() !== []) {
            $offer('status', __('proposals.change_status'), 'arrow-path', "openStatusModal({$id})", 'open-status-modal', true);
        }

        if ($proposal->status === \Modules\Tracking\Enums\ProposalStatus::Submitted) {
            $offer('note', __('proposals.add_negotiation_note'), 'chat-bubble-left-ellipsis', 'openNegotiationModal', 'add-negotiation-note');
        }

        // A hold is a flag, not a move (W-06, D-58), offered only where contracts.md §1 allows a hold.
        if ($proposal->isOnHold()) {
            $offer('off-hold', __('proposals.take_off_hold'), 'play-circle', 'openOffHoldModal', 'open-off-hold-modal');
        } elseif (in_array($proposal->status, [\Modules\Tracking\Enums\ProposalStatus::Submitted, \Modules\Tracking\Enums\ProposalStatus::ConceptNoteSubmitted], true)) {
            $offer('hold', __('proposals.put_on_hold'), 'pause-circle', 'openHoldModal', 'open-hold-modal');
        }

        // Older grants were approved without their actual dates; donor reports need them (SetGrantDates).
        if ($proposal->status->isApprovedByDonor() && $proposal->lacksGrantDates()) {
            $offer('grant-dates', __('proposals.set_grant_dates'), 'calendar', 'openGrantDatesModal', 'open-grant-dates-modal', true);
        }

        if ($proposal->status === \Modules\Tracking\Enums\ProposalStatus::Active) {
            $offer('extend', __('proposals.extend_proposal'), 'calendar-days', 'openExtensionModal', 'open-extension-modal');
        }

        if ($this->canRecordFinalReportAcceptance) {
            $offer('final', __('proposals.record_final_report_acceptance'), 'document-check', 'openAcceptanceModal', 'open-final-report-modal', true);
        }
    }

    if ($this->pendingChangeRequestId !== null) {
        $offer('change-open', __('proposals.change.open_button'), 'document-magnifying-glass', 'openChangeRequestModal', 'open-change-request');
    } elseif ($user?->can('requestChange', $proposal) === true) {
        $offer('change-request', __('proposals.change.request_button'), 'pencil-square', 'openChangeRequest', 'request-change-button');
    }

    if ($this->canRecordAgreement) {
        $offer('agreement', __('funding_agreements.record_agreement'), 'banknotes', 'openAgreementCreate', 'record-agreement-button');
    }

    if ($user?->can('correctStatus', $proposal) === true && $proposal->status->isTerminal()) {
        $offer('correct', __('proposals.correct_status'), 'arrow-uturn-left', "openCorrectModal({$id})", 'open-correct-status-modal');
    }

    // The first primary-toned action leads; the next ones in order fill the secondary slots; the rest go under More.
    $leadKey = collect($headButtons)->firstWhere('primary', true)['key'] ?? null;
    $others = array_values(array_filter($headButtons, fn (array $button): bool => $button['key'] !== $leadKey));
    $visibleSecondary = array_slice($others, 0, $secondarySlots ?? 2);
    $menuButtons = array_slice($others, $secondarySlots ?? 2);
    $leadButton = $leadKey === null ? null : collect($headButtons)->firstWhere('key', $leadKey);
@endphp

<div class="flex flex-wrap items-center gap-2 @3xl/detail:shrink-0 @3xl/detail:flex-nowrap" data-proposal-actions>
    <x-ui.enum-badge
        :case="$proposal->status"
        :label="$proposal->statusLabel()"
        :tone="$proposal->isOnHold() ? \App\Enums\StatusTone::Warn : null"
    />
    <x-ui.tag>{{ $proposal->phase->label() }}</x-ui.tag>

    @foreach ($visibleSecondary as $button)
        <x-ui.button size="sm" :icon="$button['icon']" wire:click="{{ $button['call'] }}" data-test="{{ $button['test'] }}">{{ $button['label'] }}</x-ui.button>
    @endforeach

    @if ($leadButton !== null)
        <x-ui.button tone="primary" size="sm" :icon="$leadButton['icon']" wire:click="{{ $leadButton['call'] }}" data-test="{{ $leadButton['test'] }}">{{ $leadButton['label'] }}</x-ui.button>
    @endif

    @if ($menuButtons !== [])
        <x-ui.action-menu size="sm" data-test="proposal-actions-more">
            @foreach ($menuButtons as $button)
                <flux:menu.item :icon="$button['icon']" wire:click="{{ $button['call'] }}" data-test="{{ $button['test'] }}">{{ $button['label'] }}</flux:menu.item>
            @endforeach
        </x-ui.action-menu>
    @endif
</div>
