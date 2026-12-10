{{-- The workflow strip of ⚡show.blade.php: the secondary actions this viewer may take now. Submit and Validate live in _show-actionbar; the reopen requests sit in _show-aside. --}}
@use('Modules\Tracking\Enums\MonthlyReportStatus')
@use('Modules\Tracking\Enums\ReopenRequestStatus')

@php
    $hasPendingRequest = $report->reopenRequests->contains('status', ReopenRequestStatus::Pending);
    $showsActions = $abilities['return'] || $abilities['update']
        || ($abilities['requestReopen'] && ! $hasPendingRequest) || $this->decidableRequest !== null
        || ($abilities['markSeen'] && $report->seen_by_meal_at === null) || $abilities['delete'];
@endphp

@if ($showsActions)
    <div class="mrp-actions flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2">
            @if ($abilities['return'])
                <x-button variant="quiet" icon="arrow-uturn-left" class="rtl:[&_svg]:-scale-x-100" wire:click="openReturnModal" data-test="return-button">{{ __('monthly_reports.return') }}</x-button>
            @endif

            @if ($abilities['requestReopen'] && ! $hasPendingRequest)
                <x-button variant="quiet" icon="lock-open" wire:click="openReopenModal" data-test="reopen-button">{{ __('monthly_reports.request_reopen') }}</x-button>
            @endif

            @if ($this->decidableRequest !== null)
                <x-button variant="primary" icon="scale" wire:click="openDecisionModal({{ $this->decidableRequest->id }})" data-test="decide-button">{{ __('monthly_reports.decide_reopen') }}</x-button>
            @endif

            @if ($abilities['markSeen'] && $report->seen_by_meal_at === null)
                <x-button variant="quiet" icon="eye" wire:click="markSeen" target="markSeen" data-test="mark-seen-button">{{ __('monthly_reports.mark_seen') }}</x-button>
            @endif

            @if ($abilities['update'])
                <x-button variant="quiet" icon="arrow-path" wire:click="refreshLines" target="refreshLines" data-test="refresh-lines-button">{{ __('monthly_reports.refresh_lines') }}</x-button>
            @endif

            @if ($abilities['delete'])
                <x-button variant="ghost" icon="trash" class="ms-auto" wire:click="openDeleteModal" data-test="delete-button">{{ __('monthly_reports.delete_draft') }}</x-button>
            @endif
        </div>

        @error('workflow')
            <p class="text-sm font-semibold text-status-critical" role="alert">{{ $message }}</p>
        @enderror
    </div>
@endif
