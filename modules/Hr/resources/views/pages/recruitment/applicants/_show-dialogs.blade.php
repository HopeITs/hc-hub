{{-- The profile's dialogs: a decision, a CV archive, a flag, a note deletion, the reviewer's own review and the erasure request. --}}
@php
    use Modules\Hr\Actions\Recruitment\RecruitmentCvArchiveService;
    use Modules\Hr\Actions\Recruitment\RecruitmentEvaluationIndicators;
    use Modules\Hr\Enums\RecruitmentApplicationStatus as Stage;
    use Modules\Hr\Enums\RecruitmentEvaluationRecommendation;
    use Modules\Hr\Models\RecruitmentApplicationFlag;
    use Modules\Hr\Support\Recruitment\RecruitmentConfig;

    $muted = 'text-secondary-medium dark:text-ink-muted';
    // The indicators the flag may name are those of the position the candidate applied for.
    $flagIndicators = $flagApplicationId
        ? app(RecruitmentEvaluationIndicators::class)->forApplication($applications->firstWhere('id', $flagApplicationId) ?? $applications->first())
        : collect();
    $statusApplication = $statusApplicationId ? $applications->firstWhere('id', $statusApplicationId) : null;
    $archiveFile = $archiveFileId ? $applications->flatMap->files->merge($profile['orphans'])->firstWhere('id', $archiveFileId) : null;
    $needsReason = $archiveFile !== null && app(RecruitmentCvArchiveService::class)->requiresReason($archiveFile);
    $deletingNote = $deletingNoteId ? $this->notes->firstWhere('id', $deletingNoteId) : null;
    $maxText = (int) RecruitmentConfig::get('recruitment.evaluations.max_text_length', 5000);
@endphp

<x-ui.modal wire:model="showStatus" size="md" :title="__('hr_recruitment.applicant_ui.decisions.titles.'.$statusTarget)" :description="__('hr_recruitment.applicant_ui.statuses.'.$statusFrom).' → '.__('hr_recruitment.applicant_ui.statuses.'.$statusTarget)" submit="changeStatus">
    @if ($statusTarget !== '' && $statusFrom !== null)
        @if (in_array($statusTarget, [Stage::Shortlisted, Stage::Selected], true) && $statusApplication !== null)
            @php
                $cvScans = $statusApplication->files
                    ->where('file_type', \Modules\Hr\Models\RecruitmentApplicantFile::TYPE_CV)
                    ->reject(fn ($file) => $file->isArchived())
                    ->pluck('scan_status')->unique()->values();
            @endphp
            <div class="flex flex-wrap gap-2" data-decision-cv>
                @forelse ($cvScans as $scan)
                    <x-tag>{{ __('hr_recruitment.applicant_ui.decisions.cv_status', ['status' => __('hr_recruitment.applicant_ui.scan.'.$scan)]) }}</x-tag>
                @empty
                    <x-tag>{{ __('hr_recruitment.applicant_ui.decisions.cv_missing') }}</x-tag>
                @endforelse
            </div>
            @if ($cvScans->isEmpty() || $cvScans->contains(fn ($scan) => $scan !== 'clean'))
                <p role="status" class="rounded-control bg-soft p-3 text-small text-ink">{{ __('hr_recruitment.applicant_ui.decisions.cv_warning') }}</p>
            @endif
        @endif
        @if ($statusTarget === Stage::Rejected)
            <x-ui.form-select wire:model="statusReasonCode" :label="__('hr_recruitment.applicant_ui.decisions.reason_code')" placeholder="—" required>
                @foreach ($profile['rejectionReasons'] as $code)
                    <option value="{{ $code }}">{{ __('hr_recruitment.applicant_ui.decisions.rejection_reasons.'.$code) }}</option>
                @endforeach
            </x-ui.form-select>
            @error('statusReasonCode')<p class="text-sm text-status-critical">{{ $message }}</p>@enderror
            @error('reasonCode')<p class="text-sm text-status-critical">{{ $message }}</p>@enderror
        @endif
        <x-ui.form-textarea wire:model="statusReason" :label="__('hr_recruitment.applicant_ui.decisions.internal_note')" :help="__('hr_recruitment.applicant_ui.decisions.internal_note_hint')" rows="3" required dir="auto" />
        @if ($statusTarget === Stage::Rejected)
            @if ($statusApplication?->rejectionNotice?->isSettled())
                <p class="text-sm {{ $muted }}">{{ __('hr_recruitment.applicant_ui.decisions.already_notified') }}</p>
            @else
                <flux:checkbox wire:model="statusNotify" :label="__('hr_recruitment.applicant_ui.decisions.notify')" :description="__('hr_recruitment.applicant_ui.decisions.notify_hint')" />
            @endif
        @endif
        <p class="text-sm {{ $muted }}">{{ __('hr_recruitment.applicant_ui.status_change.confirm') }}</p>
    @endif
    <x-slot:actions>
        <x-button type="submit" :variant="$statusTarget === Stage::Rejected ? 'outline' : 'primary'" target="changeStatus">{{ __('hr_recruitment.applicant_ui.decisions.confirm.'.$statusTarget) }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showArchive" size="md" :title="__('hr_recruitment.applicant_ui.cv_archive.archive_title')" :description="$needsReason ? __('hr_recruitment.applicant_ui.cv_archive.archive_hint_no_vacancy') : __('hr_recruitment.applicant_ui.cv_archive.archive_hint')" submit="archiveCv">
    @if ($archiveFile)
        <x-ui.form-textarea wire:model="archiveReason" :label="__('hr_recruitment.applicant_ui.cv_archive.reason')" rows="3" :required="$needsReason" dir="auto" />
    @endif
    <x-slot:actions>
        <x-button type="submit" variant="primary" target="archiveCv">{{ __('hr_recruitment.applicant_ui.cv_archive.archive_confirm') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showFlag" size="md" :title="__('hr_recruitment.applicant_ui.flags.add')" submit="createFlag">
    @if ($flagApplicationId)
        <x-ui.form-select wire:model.live="flagType" :label="__('hr_recruitment.applicant_ui.flags.type')" required>
            @foreach (RecruitmentApplicationFlag::types() as $option)
                <option value="{{ $option }}">{{ __('hr_recruitment.applicant_ui.flags.types.'.$option) }}</option>
            @endforeach
        </x-ui.form-select>
        <x-ui.form-select wire:model="flagIndicator" :label="__('hr_recruitment.evaluation_indicators.title')" required>
            <option value="">{{ __('hr_recruitment.evaluation_indicators.select') }}</option>
            @foreach ($flagIndicators as $indicator)
                <option value="{{ $indicator->key }}">{{ $indicator->label() }}</option>
            @endforeach
        </x-ui.form-select>
        {{-- Where HR's assessment comes from (a reference check, a call): always asked, it can move the candidate. --}}
        <x-ui.form-textarea wire:model="flagNote" :label="__('hr_recruitment.automatic_selection.assessment_source_label')" required rows="2" maxlength="1000" dir="auto" />
        @php $flagStatus = $this->applications->firstWhere('id', $flagApplicationId)?->status; @endphp
        @if ($flagStatus)
            <p class="text-sm" data-flag-impact>
                {{ __('hr_recruitment.automatic_selection.assessment_confirm_status', ['status' => __('hr_recruitment.applicant_ui.statuses.'.$flagStatus)]) }}
                {{ __('hr_recruitment.automatic_selection.assessment_confirm_impact') }}
            </p>
        @endif
    @endif
    <x-slot:actions>
        <x-button type="submit" variant="primary" target="createFlag">{{ __('hr_recruitment.applicant_ui.flags.add') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.confirm-modal wire:model="showNoteDelete" :title="__('hr_recruitment.applicant_ui.notes.delete')" :message="__('hr_recruitment.applicant_ui.notes.delete_hint')" confirm="deleteNote" :confirm-label="__('hr_recruitment.applicant_ui.notes.delete_confirm')" tone="neutral">
    @if ($deletingNote)
        <x-ui.form-textarea wire:model="deletionReason" :label="__('hr_recruitment.applicant_ui.notes.deletion_reason')" rows="2" :required="(bool) $deletingNote->is_sensitive" dir="auto" />
    @endif
</x-ui.confirm-modal>

<x-ui.modal wire:model="showReview" size="lg" :title="__('hr_recruitment.applicant_ui.profile_reviews.my_review')" :description="__('hr_recruitment.applicant_ui.profile_reviews.advisory')" submit="saveReview">
    @if ($reviewApplicationId)
        @error('review')
            <div role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary px-3 py-2 text-sm">
                <span>{{ $message }}</span>
                <x-button variant="ghost" size="sm" wire:click="openReview({{ $reviewApplicationId }})">{{ __('hr_recruitment.applicant_ui.profile_reviews.reload') }}</x-button>
            </div>
        @enderror
        <x-ui.form-segmented wire:model="recommendation" :label="__('hr_recruitment.applicant_ui.profile_reviews.recommendation')" :options="array_map(fn (string $value): array => ['value' => $value, 'label' => __('hr_recruitment.applicant_ui.evaluations.recommendations.'.$value)], RecruitmentEvaluationRecommendation::values())" />
        <div class="grid gap-4 md:grid-cols-2">
            <x-ui.form-textarea wire:model="pros" :label="__('hr_recruitment.applicant_ui.profile_reviews.pros')" rows="3" maxlength="{{ $maxText }}" dir="auto" />
            <x-ui.form-textarea wire:model="cons" :label="__('hr_recruitment.applicant_ui.profile_reviews.cons')" rows="3" maxlength="{{ $maxText }}" dir="auto" />
        </div>
        <x-ui.form-textarea wire:model="reviewNotes" :label="__('hr_recruitment.applicant_ui.profile_reviews.notes')" rows="3" maxlength="{{ $maxText }}" dir="auto" />
    @endif
    <x-slot:actions>
        <x-button type="submit" variant="primary" target="saveReview">{{ $expectedVersion ? __('hr_recruitment.applicant_ui.profile_reviews.update') : __('hr_recruitment.applicant_ui.profile_reviews.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

@if ($profile['mayErase'])
    {{-- A plain POST to the erasure controller: the policy is asked there again and every attempt is audited. --}}
    <x-ui.modal wire:model="showErasure" size="md" :title="__('hr_recruitment.hub.applicants.erasure_title')" :description="__('hr_recruitment.hub.applicants.erasure_hint')">
        <form id="erasure-form" method="POST" action="{{ route('hr.recruitment.applicants.erasure', ['applicant' => $applicant->id]) }}" class="space-y-4">
            @csrf
            <label class="block space-y-1 text-sm">
                <span class="font-semibold">{{ __('hr_recruitment.hub.applicants.erasure_channel') }}</span>
                <select name="channel" required class="h-10 w-full rounded-lg border border-panel-border bg-white px-3 dark:bg-surface-1">
                    <option value="">—</option>
                    @foreach ((array) RecruitmentConfig::get('recruitment-privacy.erasure.channels', []) as $channel)
                        <option value="{{ $channel }}">{{ __('hr_recruitment.hub.applicants.erasure_channels.'.$channel) }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" name="confirm" value="1" required class="mt-0.5 size-4 rounded border-secondary-light" />
                <span>{{ __('hr_recruitment.hub.applicants.erasure_confirm') }}</span>
            </label>
        </form>
        <x-slot:actions>
            <x-button type="submit" form="erasure-form" variant="outline">{{ __('hr_recruitment.hub.applicants.erasure_submit') }}</x-button>
        </x-slot:actions>
    </x-ui.modal>
@endif
