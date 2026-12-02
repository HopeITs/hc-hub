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
