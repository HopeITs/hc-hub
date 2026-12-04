<?php

use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\RecruitmentApplicationStatusService;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentInterviewParticipant;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Inbox\EvaluationWorkItems;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentCandidateStageChanged;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

beforeEach(function () {
    // The settings load once per PHP process; every test has a fresh application.
    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
});

/*
| P4 hiring workflow: the position's requester hears of a candidate's stage,
| and a reviewer who owes an interview evaluation finds it on "Waiting on me".
| The rows are written bare, with foreign keys off for the setup only: the
| behaviour under test reads a handful of columns.
*/

/** An application whose vacancy came from a request raised by a new user; returns [application, requester]. */
function hiringApplication(): array
{
    Schema::disableForeignKeyConstraints();

    $requester = User::factory()->create();
    $request = RecruitmentRequest::query()->create([
        'request_number' => 'RR-'.fake()->unique()->numerify('####'),
        'requester_user_id' => $requester->id,
        'request_type' => 1,
    ]);
    $vacancy = Vacancy::query()->create(['position_id' => 1, 'created_from_request_id' => $request->id, 'needed_count' => 1, 'open_at' => now()]);
    $email = fake()->unique()->safeEmail();
    $applicant = RecruitmentApplicant::query()->create(['full_name' => 'Nour Haddad', 'email_normalized' => $email, 'source' => 'public']);
    $application = RecruitmentApplication::query()->create([
        'applicant_id' => $applicant->id, 'campaign_id' => 1, 'vacancy_id' => $vacancy->id, 'form_version_id' => 1,
        'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now(),
    ]);

    Schema::enableForeignKeyConstraints();

    return [$application, $requester];
}

/** The private notify step of RecruitmentApplicationStatusService, run for one stage. */
function notifyRequesterOf(RecruitmentApplication $application, string $stage): void
{
    $service = app(RecruitmentApplicationStatusService::class);

    (fn () => $this->notifyPositionRequester($application, $stage))->call($service);
}

test('the position requester is told when a candidate is shortlisted, reaches the final list or is selected', function () {
    Notification::fake();
    [$application, $requester] = hiringApplication();

    foreach (RecruitmentCandidateStageChanged::STAGES as $stage) {
        notifyRequesterOf($application, $stage);
    }

    $bodies = Notification::sent($requester, RecruitmentCandidateStageChanged::class)
        ->map(fn (RecruitmentCandidateStageChanged $notice): string => $notice->toArray($requester)['body']['en'])
        ->all();

    expect($bodies)->toBe([
        'A candidate was shortlisted for your recruitment request.',
        'A candidate reached the final list for your recruitment request.',
        'A candidate was selected for your recruitment request.',
    ]);
});

test('the stage notice goes to the manager HR opened the position for, and links to his own request', function () {
    Notification::fake();
    [$application, $requester] = hiringApplication();
    $actual = User::factory()->create();
    RecruitmentRequest::query()->whereKey($application->vacancy->created_from_request_id)->update(['actual_requester_user_id' => $actual->id]);

    notifyRequesterOf($application->fresh(), 'selected');

    Notification::assertNotSentTo($requester, RecruitmentCandidateStageChanged::class);
    Notification::assertSentTo($actual, RecruitmentCandidateStageChanged::class, function (RecruitmentCandidateStageChanged $notice) use ($actual, $application): bool {
        $url = $notice->toArray($actual)['url'];

        return $url === route('hr.recruitment.requests.show', ['requestId' => $application->vacancy->created_from_request_id])
            && $notice->toArray($actual)['body']['ar'] === 'تم اختيار مرشح لطلب التوظيف الخاص بك.';
    });
});

/** An interview held an hour ago with the reviewer on it; returns [interview, reviewer]. */
function heldInterviewWithReviewer(string $role = 'interviewer', bool $activeEmployee = true): array
{
    [$application] = hiringApplication();
    $reviewer = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => $activeEmployee])->id]);

    $interview = RecruitmentInterview::query()->create([
        'application_id' => $application->id, 'interview_type' => 'first', 'status' => 'completed',
        'scheduled_at' => now()->subHours(2), 'ends_at' => now()->subHour(), 'location_type' => 'online', 'created_by_user_id' => $reviewer->id,
    ]);
    RecruitmentInterviewParticipant::query()->create(['interview_id' => $interview->id, 'user_id' => $reviewer->id, 'role' => $role]);

    return [$interview, $reviewer];
}

test('an owed interview evaluation waits on the reviewer, in the registry, until they write it', function () {
    [$interview, $reviewer] = heldInterviewWithReviewer();
    $source = app(EvaluationWorkItems::class);

    expect(array_map(fn (object $registered): string => $registered::class, app(ModuleRegistry::class)->workItemSources()))->toContain(EvaluationWorkItems::class)
        ->and($source->allows($reviewer))->toBeTrue()
        ->and($source->count($reviewer))->toBe(1);

    $items = $source->items($reviewer);

    expect($items)->toHaveCount(1)
        ->and($items[0]['title'])->toBe('Nour Haddad')
        ->and($items[0]['href'])->toBe(route('hr.recruitment.interviews.show', ['interviewId' => $interview->id]).'#my-evaluation');

    $interview->evaluations()->create([
        'reviewer_user_id' => $reviewer->id, 'recommendation' => 'hire', 'pros' => 'Clear', 'cons' => 'None', 'notes' => 'Good', 'version' => 1, 'submitted_at' => now(),
    ]);

    expect($source->count($reviewer))->toBe(0)->and($source->allows($reviewer))->toBeFalse();
});

test('nobody else, and no one who is only a viewer or no longer an employee, is asked for an evaluation', function () {
    [, $reviewer] = heldInterviewWithReviewer();
    [, $observerOnly] = heldInterviewWithReviewer('note-taker');
    [, $gone] = heldInterviewWithReviewer(activeEmployee: false);
    $source = app(EvaluationWorkItems::class);

    expect($source->count($reviewer))->toBe(1)
        ->and($source->count(User::factory()->create()))->toBe(0)
        ->and($source->allows($observerOnly))->toBeFalse()
        ->and($source->allows($gone))->toBeFalse()
        ->and($source->items($gone))->toBe([]);
});
