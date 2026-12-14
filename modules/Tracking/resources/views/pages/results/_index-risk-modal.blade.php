{{-- The program risk form (ManagesProgramRisks). The form itself is components/risks/form-modal, shared with the proposal logframe. --}}
<x-tracking::risks.form-modal
    show="showRiskModal"
    form="riskForm"
    submit="saveRisk"
    close="closeRiskForm"
    :open="$showRiskModal"
    :editing="$editingRiskId !== null"
    :suggestions="$this->riskSuggestions"
/>

{{-- The hub asks in its own dialog, never the browser's confirm(). --}}
<x-ui.confirm-modal
    wire:model="showRemoveRiskModal"
    close="cancelDeleteRisk"
    :title="__('risks.detach_confirm_title')"
    :message="__('results_framework.remove_risk_confirm')"
    confirm="deleteConfirmedRisk"
    :confirm-label="__('risks.detach_confirm_button')"
    confirm-test="confirm-remove-program-risk"
/>
