<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\Concerns\Recruitment;

use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\RecruitmentInterviewSchedulingService;
use Modules\Hr\Enums\RecruitmentApplicationStatus;
use Modules\Hr\Enums\RecruitmentInterviewLocationType;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentInterviewParticipant;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;
use Modules\Hr\Support\Recruitment\StaffPicker;

/**
 * Form state of the interview form: schedule one for an application, or
 * edit one. On edit a change of time or place is a reschedule and needs a
 * reason; the service decides that from what changed. The status and start
 * time the form opened with are locked and handed to the service, which
 * refuses if someone else changed the interview in between.
 *
 * An M7 tie-break draft (AwaitingScheduling) opens through the edit route but
 * is not an edit: it has no slot to change, so the form starts empty, asks
 * for no reschedule reason, and save gives the draft its first slot through
 * scheduleDraft(), which keeps the draft's number and round.
 */
trait ManagesInterviewForm
{
    #[Locked]
    public ?int $applicationId = null;

    #[Locked]
    public ?int $interviewId = null;

    #[Locked]
    public ?string $expectedStatus = null;

    #[Locked]
    public ?string $expectedStartsAt = null;

    public const OBJECTIVE_OTHER = 'other';

    /** The interview is an M7 tie-break draft being given its first slot. */
    #[Locked]
    public bool $isDraft = false;

    /**
     * A preset key from config recruitment.interviews.objectives, OBJECTIVE_OTHER,
     * or none ('' or null: the select sends null for its empty option).
     */
    public ?string $objective = null;

    /** HR's own words, when $objective is OBJECTIVE_OTHER. */
    public string $objectiveOther = '';

    /** Local wall-clock time, Y-m-d\TH:i, in Damascus time. */
    public string $startsAt = '';

    public int|string $duration = 60;

    public string $locationType = RecruitmentInterviewLocationType::InPerson;

    public string $locationValue = '';

    public string $meetingUrl = '';

    /** @var array<int|string, string> [user_id => role] */
    public array $participants = [];

    /** @var array<string, int|string> [required seat => attendee user id] */
    public array $requiredParticipants = [];

    /** @var array<string, int> [required seat => role owner user id] */
    #[Locked]
    public array $requiredParticipantOwners = [];

    public string $newParticipantId = '';

    public string $newParticipantRole = RecruitmentInterviewParticipant::ROLE_INTERVIEWER;

    /** Edit only: why the time or place is changing. Internal, never emailed. */
    public string $reason = '';

    public bool $notifyCandidate = true;

    protected function fillForEdit(RecruitmentInterview $interview, RecruitmentInterviewSchedulingService $scheduling): void
    {
        if ($interview->isAwaitingScheduling()) {
            $this->fillForDraft($interview, $scheduling);

            return;
        }

        $this->interviewId = $interview->getKey();
        $this->applicationId = $interview->application_id;
        $this->expectedStatus = $interview->status;
        $this->expectedStartsAt = $interview->scheduled_at->toIso8601String();
        $this->fillObjective($interview->objective);
        $this->startsAt = $interview->scheduled_at->copy()->setTimezone($scheduling->timezone())->format('Y-m-d\TH:i');
        $this->duration = $interview->ends_at ? (int) $interview->scheduled_at->diffInMinutes($interview->ends_at) : 60;
        $this->locationType = $interview->location_type;
        $this->locationValue = (string) $interview->location_value;
        // The link is loaded only for a viewer allowed to see it; the form is HR-only anyway.
        $this->meetingUrl = Gate::allows('viewMeetingLink', $interview) ? (string) $interview->meeting_url : '';
        $this->fillRequiredSeats($scheduling->requiredParticipantAssignments($this->viewer(), $interview->application, $interview));
        $this->participants = $interview->currentParticipants()
            ->whereNotIn('user_id', array_values($this->requiredParticipants))
            ->pluck('role', 'user_id')->all();
    }

    protected function fillForCreate(RecruitmentApplication $application, RecruitmentInterviewSchedulingService $scheduling): void
    {
        $this->applicationId = $application->getKey();
        $this->duration = (int) RecruitmentConfig::get('recruitment.interviews.default_duration_minutes', 60);
        $this->fillRequiredSeats($scheduling->requiredParticipantAssignments($this->viewer(), $application));

        $date = request()->query('date');
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && $date >= now()->toDateString()) {
            $this->startsAt = $date.'T09:00';
        }

        if ($application->status === RecruitmentApplicationStatus::Finalist) {
            $this->fillObjective('final_interview');
        }
    }

    /** Form state only; the list is validated again, user by user, on save. */
    public function addParticipant(): void
    {
        $userId = filter_var($this->newParticipantId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($userId === false || ! in_array($this->newParticipantRole, RecruitmentInterviewParticipant::roles(), true)) {
            return;
        }

        if (in_array($userId, array_map('intval', array_values($this->requiredParticipants)), true)) {
            return;
        }

        $this->participants[$userId] = $this->newParticipantRole;
        $this->newParticipantId = '';
        $this->resetErrorBag('participants');
    }

    public function removeParticipant(int $userId): void
    {
        unset($this->participants[$userId]);
    }

    /** @return array<string, mixed> what the service validates */
    protected function interviewInput(): array
    {
        return [
            'objective' => $this->objectiveValue(),
            'startsAt' => $this->startsAt,
            'duration' => $this->duration,
            'locationType' => $this->locationType,
            'locationValue' => $this->locationValue,
            'meetingUrl' => $this->meetingUrl,
            'participants' => $this->participants,
            'requiredParticipants' => array_map('intval', $this->requiredParticipants),
        ];
    }

    /**
     * Active staff the panel can be picked from, by name: only active
     * employees can be added.
     *
     * @return array<int, string> user id => "name · position · email"
     */
    protected function staffOptions(): array
    {
        return StaffPicker::options(User::query());
    }

    /**
     * A tie-break draft: nothing to edit yet, so the slot starts empty, as for
     * a new interview, and the panel from the seats' owners. Scheduling it is
     * scheduling for its application, so that ability is asked too.
     */
    private function fillForDraft(RecruitmentInterview $draft, RecruitmentInterviewSchedulingService $scheduling): void
    {
        Gate::authorize('schedule', [RecruitmentInterview::class, $draft->application]);

        $this->isDraft = true;
        $this->interviewId = $draft->getKey();
        $this->applicationId = $draft->application_id;
        $this->expectedStatus = $draft->status;
        $this->expectedStartsAt = '';
        $this->fillObjective($draft->objective);
        $this->duration = (int) RecruitmentConfig::get('recruitment.interviews.default_duration_minutes', 60);
        $this->fillRequiredSeats($scheduling->requiredParticipantAssignments($this->viewer(), $draft->application, $draft));
        $this->participants = $draft->currentParticipants()
            ->whereNotIn('user_id', array_values($this->requiredParticipants))
            ->pluck('role', 'user_id')->all();
    }

    /** What is stored: a preset key, HR's own words, or null. */
    private function objectiveValue(): ?string
    {
        $value = $this->objective === self::OBJECTIVE_OTHER ? $this->objectiveOther : (string) $this->objective;

        return trim($value) ?: null;
    }

    private function fillObjective(?string $stored): void
    {
        $stored = trim((string) $stored);

        if ($stored === '' || in_array($stored, RecruitmentInterview::objectivePresets(), true)) {
            $this->objective = $stored;
            $this->objectiveOther = '';

            return;
        }

        $this->objective = self::OBJECTIVE_OTHER;
        $this->objectiveOther = $stored;
    }

    /** @param  array<string, array{owner_id: int, attendee_id: int}>  $assignments */
    private function fillRequiredSeats(array $assignments): void
    {
        $this->requiredParticipantOwners = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => (int) $assignment['owner_id']])->all();
        $this->requiredParticipants = collect($assignments)->mapWithKeys(fn (array $assignment, string $seat): array => [$seat => (int) $assignment['attendee_id']])->all();
    }
}
