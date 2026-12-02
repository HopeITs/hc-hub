{{--
    The funding dialogs of proposals/show: agreement, tranche and unlinking a funded project.
--}}
<x-tracking::funding.agreement-modal
    :open="$showAgreementModal"
    :editing="$editingAgreementId !== null"
    :warning="$showAgreementModal ? $this->agreementStatusWarning : null"
    :delete-blocker="$showAgreementModal ? $this->agreementDeleteBlocker : null"
    :locked-currency="$showAgreementModal && $this->agreementCurrencyLocked ? $agreementCurrency : null"
    :confirming-delete="$confirmingAgreementDelete"
    :donor-name="$showAgreementModal ? $this->agreementDonorName : null"
    :installments="$installments"
    :installments-total="$this->installmentsTotal"
    :installments-differ="$this->installmentsDifferFromBudget"
    :currency-code="$agreementCurrency"
    :locked-proposal-name="$this->proposal->name.' · '.$this->proposal->internal_project_number"
/>

@canany(['transfers.create', 'transfers.update'])
    <x-tracking::funding.transfer-modal
        :open="$showTransferModal"
        :editing="$editingTransferId !== null"
        :agreement-options="$showTransferModal ? $this->agreementOptions : []"
        :account-options="$showTransferModal ? $this->accountOptions : []"
        :confirming-delete="$confirmingTransferDelete"
    />
@endcanany

<x-ui.confirm-modal
    icon="link-slash"
    wire:model="showUnlinkModal"
    tone="neutral"
    :title="__('proposals.stop_funding_this_project')"
    :message="$unlinkingProjectId !== null && ($unlinking = $this->projects->firstWhere('project_id', $unlinkingProjectId)) !== null ? __('proposals.unlink_project_consequence', ['name' => $unlinking->headline()]) : null"
    confirm="unlinkProject"
    :confirm-label="$this->unlinkDeletesTargets ? __('proposals.unlink_with_targets') : __('proposals.unlink_project')"
    confirm-test="confirm-unlink-project"
>
    @if ($showUnlinkModal)
        @if ($unlinkTargets['count'] > 0)
            <x-tracking::proposals.targets-notice
                :body="trans_choice('proposals.location_targets_body', $unlinkTargets['count'], ['count' => $unlinkTargets['count']])"
                :reported="$unlinkTargets['reported'] > 0 ? trans_choice('proposals.location_targets_reported', $unlinkTargets['reported'], ['count' => $unlinkTargets['reported']]) : null"
                :no-right="$unlinkTargets['reported'] === 0 && ! $this->unlinkDeletesTargets ? __('proposals.location_targets_no_right') : null"
                :url="route('proposals.show', ['proposal' => $this->proposal, 'tab' => 'targets'])"
            />
        @endif
        <flux:error name="project" />
    @endif
</x-ui.confirm-modal>
