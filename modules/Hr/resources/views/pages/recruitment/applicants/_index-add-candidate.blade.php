{{-- M5: a candidate of a campaign with no application stage, added by HR (AddsCandidates). --}}
@if ($addCampaign = $this->addCandidateCampaign)
    <x-ui.modal wire:model="showAddCandidate" size="md" :title="__('hr_recruitment.applicant_ui.add_candidate.title')" :description="__('hr_recruitment.applicant_ui.add_candidate.hint', ['position' => $addCampaign->vacancy?->position?->title ?? '—'])" submit="saveCandidate">
        @error('candidate')
            <p role="alert" class="rounded-md border border-status-critical/40 p-3 text-sm text-status-critical">{{ $message }}</p>
        @enderror

        <x-ui.form-input wire:model="candidateName" :label="__('hr_recruitment.applicant_ui.add_candidate.full_name')" maxlength="191" autocomplete="off" required dir="auto" />
        <div class="grid gap-4 sm:grid-cols-2">
            <x-ui.form-input wire:model="candidatePhone" type="tel" inputmode="numeric" dir="ltr" :label="__('hr_recruitment.applicant_ui.add_candidate.phone')" required />
            <x-ui.form-input wire:model="candidateEmail" type="email" dir="ltr" autocomplete="off" :label="__('hr_recruitment.applicant_ui.add_candidate.email')" />
        </div>
        <x-ui.form-file wire:model="candidateCv" :label="__('hr_recruitment.applicant_ui.add_candidate.cv')" :help="__('hr_recruitment.applicant_ui.add_candidate.cv_hint')" accept=".pdf,.doc,.docx" />
        <x-ui.form-textarea wire:model="candidateNote" :label="__('hr_recruitment.applicant_ui.add_candidate.note')" rows="3" maxlength="5000" dir="auto" />

        <x-slot:actions>
            <x-button type="submit" variant="primary" target="saveCandidate">{{ __('hr_recruitment.applicant_ui.add_candidate.save') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>
@endif
