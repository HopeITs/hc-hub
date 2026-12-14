{{--
    The funding dialogs of proposals/show: agreement and tranche.
--}}
<x-tracking::funding.agreement-modal
    :open="$showAgreementModal"
    :editing="$editingAgreementId !== null"
    :warning="$showAgreementModal ? $this->agreementStatusWarning : null"
    :delete-blocker="$showAgreementModal ? $this->agreementDeleteBlocker : null"
    :locked-currency="$showAgreementModal && $this->agreementCurrencyLocked ? $agreementCurrency : null"
    :confirming-delete="$confirmingAgreementDelete"
    :donor-name="$showAgreementModal ? $this->agreementDonorName : null"
    :proposal-info="$showAgreementModal ? $this->agreementProposalInfo : null"
    :currency-code="$agreementCurrency"
    :locked-proposal-name="$this->proposal->name.' · '.$this->proposal->internal_project_number"
/>

@canany(['transfers.create', 'transfers.update'])
    <x-tracking::funding.transfer-modal
        :open="$showTransferModal"
        :editing="$editingTransferId !== null"
        :agreement-options="$showTransferModal ? $this->agreementOptions : []"
        :account-options="$showTransferModal ? $this->accountOptions : []"
        :installment-options="$showTransferModal ? $this->installmentOptions : []"
        :every-installment-paid="$showTransferModal && $this->everyInstallmentPaid"
        :agreement-chosen="$transferAgreementId !== ''"
        :confirming-delete="$confirmingTransferDelete"
    />
@endcanany
