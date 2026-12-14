<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Modules\Hr\Actions\Recruitment\AutoShortlistService;
use Modules\Hr\Actions\Recruitment\RecruitmentApplicationStatusService;
use Modules\Hr\Enums\HiringCampaignStatus;
use Modules\Hr\Enums\RecruitmentApplicationStatus as Status;
use Modules\Hr\Enums\RecruitmentFileScanStatus;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplicantFile;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentApplicationDecision;
use Modules\Hr\Models\RecruitmentCvAnalysis;
use Modules\Hr\Models\RecruitmentRejectionNotice;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentRequestPositionDetail;
use Modules\Hr\Models\RecruitmentRequestVersion;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * hc-hr M4, ported 2026-12-13: when a campaign closes, the best-matching
 * submitted applications fill the shortlist up to recruitment.cv.shortlist_limit
 * and the rest are archived by the system, without a rejection notice.
 */
beforeEach(function () {
    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
    RecruitmentConfig::load();
    config(['recruitment.ai_screening.enabled' => false]);
});

/** A campaign whose request asks for skills, so CVs are scored against it. */
function shortlistCampaign(array $attributes = []): HiringCampaign
{
    Schema::disableForeignKeyConstraints();
    $request = RecruitmentRequest::query()->forceCreate([
        'request_number' => 'REQ-'.strtoupper(uniqid()), 'requester_user_id' => 1, 'request_type' => 1, 'mode' => 1, 'status' => 1,
    ]);
    $version = RecruitmentRequestVersion::query()->forceCreate([
        'request_id' => $request->id, 'version_no' => 1, 'snapshot_json' => [], 'created_by_user_id' => 1, 'submitted_at' => now(),
    ]);
    RecruitmentRequestPositionDetail::query()->forceCreate(['request_version_id' => $version->id, 'required_skills' => "Excel\nAccounting"]);
    $vacancy = Vacancy::query()->forceCreate([
        'position_id' => 1, 'created_from_request_id' => $request->id, 'status' => 'open', 'needed_count' => 1, 'filled_count' => 0, 'open_at' => now(),
    ]);
    $campaign = HiringCampaign::query()->forceCreate([
        'vacancy_id' => $vacancy->id, 'status' => HiringCampaignStatus::Open->value, 'link_mode' => 'public',
        'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(10), 'created_by_user_id' => 1, ...$attributes,
    ]);
    Schema::enableForeignKeyConstraints();

    return $campaign;
}

/**
 * Applications whose read CV gives exactly these scores (the request names
 * skills only, so the score is the matched share).
 *
 * @param  list<int>  $scores  multiples of 10
 * @param  list<int>  $submittedDaysAgo
 * @return list<RecruitmentApplication>
 */
function scoredFor(HiringCampaign $campaign, array $scores, array $submittedDaysAgo = []): array
{
    Schema::disableForeignKeyConstraints();

    $applications = array_map(function (int $score, int $i) use ($campaign, $submittedDaysAgo): RecruitmentApplication {
        $email = fake()->unique()->safeEmail();
        $applicant = RecruitmentApplicant::query()->create(['full_name' => 'Applicant '.$i, 'email_normalized' => $email, 'source' => 'public']);
        $application = RecruitmentApplication::query()->create([
            'applicant_id' => $applicant->id, 'campaign_id' => $campaign->id, 'vacancy_id' => $campaign->vacancy_id, 'form_version_id' => 1,
            'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now()->subDays($submittedDaysAgo[$i] ?? 1)->subSeconds($i),
        ]);
        $file = RecruitmentApplicantFile::query()->forceCreate([
            'applicant_id' => $applicant->id, 'application_id' => $application->id, 'file_type' => RecruitmentApplicantFile::TYPE_CV,
            'scan_status' => RecruitmentFileScanStatus::Clean, 'uploaded_at' => now(),
        ]);
        RecruitmentCvAnalysis::query()->forceCreate([
            'file_id' => $file->id, 'application_id' => $application->id, 'status' => RecruitmentCvAnalysis::COMPLETED, 'analyzer_version' => 'test',
            'comparison_json' => [
                'experience' => ['outcome' => 'not_applicable'],
                'education' => ['outcome' => 'not_applicable'],
                'skills' => ['outcome' => 'assessed', 'matched' => intdiv($score, 10), 'total' => 10, 'items' => []],
            ],
            'analyzed_at' => now(),
        ]);

        return $application;
    }, $scores, array_keys($scores));

    Schema::enableForeignKeyConstraints();

    return $applications;
}

function closeAndRank(HiringCampaign $campaign): array
{
    $campaign->forceFill(['status' => HiringCampaignStatus::Closed->value])->save();

    return app(AutoShortlistService::class)->run($campaign->fresh());
}

test('the best fill the shortlist, the rest are archived by the system with no rejection notice', function () {
    config(['recruitment.cv.shortlist_limit' => 3]);
    $campaign = shortlistCampaign();
    $applications = scoredFor($campaign, [40, 90, 10, 80, 60]);

    $result = closeAndRank($campaign);

    expect($result['outcome'])->toBe(AutoShortlistService::RAN)
        ->and(array_map(fn (RecruitmentApplication $application): string => $application->fresh()->status, $applications))
        ->toBe([Status::Archived, Status::Shortlisted, Status::Archived, Status::Shortlisted, Status::Shortlisted]);

    $decision = RecruitmentApplicationDecision::query()->where('application_id', $applications[1]->id)->sole();
    expect($decision->decided_by_user_id)->toBeNull()
        ->and($decision->reason_code)->toBe(RecruitmentApplicationStatusService::REASON_AUTO_SHORTLIST)
        ->and($decision->reason_text)->toBe('90/100 · 1/5')
        ->and(RecruitmentRejectionNotice::query()->count())->toBe(0)
        ->and($campaign->fresh()->auto_shortlist_summary_json)->toMatchArray(['shortlisted' => 3, 'archived' => 2]);
});

test('a tie at the cut goes to the earlier submission, and a second run changes nothing', function () {
    config(['recruitment.cv.shortlist_limit' => 2]);
    $campaign = shortlistCampaign();
    [$top, $later, $earlier] = scoredFor($campaign, [90, 60, 60], submittedDaysAgo: [1, 1, 5]);

    closeAndRank($campaign);
    $decisions = RecruitmentApplicationDecision::query()->count();

    expect([$top->fresh()->status, $earlier->fresh()->status, $later->fresh()->status])->toBe([Status::Shortlisted, Status::Shortlisted, Status::Archived])
        ->and(app(AutoShortlistService::class)->run($campaign->fresh())['outcome'])->toBe(AutoShortlistService::NOTHING_TO_DO)
        ->and(RecruitmentApplicationDecision::query()->count())->toBe($decisions);
});

test('an open campaign and a campaign with no application stage are never ranked', function () {
    $open = shortlistCampaign();
    scoredFor($open, [90]);
    $noApplication = shortlistCampaign(['link_mode' => 'no_application', 'status' => HiringCampaignStatus::Closed->value]);

    expect(app(AutoShortlistService::class)->run($open)['outcome'])->toBe(AutoShortlistService::NOT_CLOSED)
        ->and(app(AutoShortlistService::class)->run($noApplication)['outcome'])->toBe(AutoShortlistService::EXCLUDED)
        ->and(RecruitmentApplicationDecision::query()->count())->toBe(0);
});

test('the scheduled run ranks every closed campaign that still has candidates', function () {
    config(['recruitment.cv.shortlist_limit' => 1]);
    $campaign = shortlistCampaign();
    [$best, $other] = scoredFor($campaign, [70, 30]);
    $campaign->forceFill(['status' => HiringCampaignStatus::Closed->value])->save();

    Artisan::call('recruitment:auto-shortlist');

    expect([$best->fresh()->status, $other->fresh()->status])->toBe([Status::Shortlisted, Status::Archived]);
});
