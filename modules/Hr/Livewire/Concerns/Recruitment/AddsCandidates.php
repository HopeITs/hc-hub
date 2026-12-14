<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\Concerns\Recruitment;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Hr\Actions\Recruitment\RecruitmentManualApplicantService;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * M5: "Add candidate" on the applicants list of a campaign with no
 * application stage (the Center Keeper). HR types what the candidate told
 * them; the service matches the person, refuses a second entry in the same
 * campaign, quarantines the CV and puts them straight on the shortlist.
 *
 * The campaign is read again through the visibility boundary and the policy
 * on every action; the button alone guards nothing.
 *
 * @property string $campaign the page's campaign filter
 */
trait AddsCandidates
{
    use WithFileUploads;

    public bool $showAddCandidate = false;

    public string $candidateName = '';

    public string $candidatePhone = '';

    public string $candidateEmail = '';

    public string $candidateNote = '';

    /** @var TemporaryUploadedFile|null */
    public $candidateCv = null;

    /** The filtered campaign, when it takes candidates by hand and the viewer may add them. */
    #[Computed]
    public function addCandidateCampaign(): ?HiringCampaign
    {
        if (! ctype_digit($this->campaign)) {
            return null;
        }

        $campaign = HiringCampaign::query()->visibleTo($this->viewer())->with('vacancy.position')->find((int) $this->campaign);

        return $campaign !== null && $campaign->isNoApplication() && Gate::allows('addCandidate', $campaign) ? $campaign : null;
    }

    public function openAddCandidate(): void
    {
        abort_if($this->addCandidateCampaign === null, 404);

        $this->closeAddCandidate();
        $this->showAddCandidate = true;
    }

    public function closeAddCandidate(): void
    {
        $this->reset('showAddCandidate', 'candidateName', 'candidatePhone', 'candidateEmail', 'candidateNote', 'candidateCv');
        $this->resetErrorBag();
    }

    public function saveCandidate(RecruitmentManualApplicantService $candidates): void
    {
        unset($this->addCandidateCampaign);
        $campaign = $this->addCandidateCampaign;
        abort_if($campaign === null, 404);

        $this->validate([
            'candidateCv' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:'.intdiv((int) RecruitmentConfig::get('recruitment-uploads.max_bytes', 10 * 1024 * 1024), 1024)],
        ], attributes: ['candidateCv' => __('hr_recruitment.applicant_ui.add_candidate.cv')]);

        try {
            $candidates->add($this->viewer(), $campaign, [
                'full_name' => $this->candidateName,
                'phone' => $this->candidatePhone,
                'email' => $this->candidateEmail,
            ], $this->candidateCv, $this->candidateNote);
        } catch (ValidationException $exception) {
            // The service names its fields as the old form did; the dialog's are prefixed.
            foreach ($exception->errors() as $field => $messages) {
                $this->addError(match ($field) {
                    'fullName' => 'candidateName',
                    'phone' => 'candidatePhone',
                    'email' => 'candidateEmail',
                    'note' => 'candidateNote',
                    'cv' => 'candidateCv',
                    default => 'candidate',
                }, $messages[0]);
            }

            return;
        }

        $this->closeAddCandidate();
        $this->toast(__('hr_recruitment.applicant_ui.add_candidate.added'));
    }
}
