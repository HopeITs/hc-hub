<?php

use Illuminate\Support\Facades\Schema;
use Modules\Hr\Actions\Recruitment\Cv\CvScreeningAgent;
use Modules\Hr\Actions\Recruitment\Cv\MatchScore;
use Modules\Hr\Actions\Recruitment\RecruitmentAiScreeningService;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\RecruitmentAiScreening;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentRequestPositionDetail;
use Modules\Hr\Models\RecruitmentRequestVersion;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * AI CV screening (hc-hr M4): redacted CV text to the hub's AI gateway; the
 * answer is a suggestion that feeds the match score and decides nothing.
 */
const SCREENING_CV = "Rana Haddad\nrana.haddad@example.com · +963 955 000 111\nAddress: Al-Hamidiya street, Homs\nlinkedin.com/in/rana\n\nExperience\n2019 - 2024 Case worker, field programme\n\nEducation\nBachelor of Social Work\n\nSkills\nExcel, psychosocial support";

beforeEach(function () {
    RecruitmentConfig::load();
    config(['ai.default' => 'ollama', 'ai.models.default' => 'qwen3:8b', 'recruitment.ai_screening.enabled' => true]);
});

function screeningApplication(array $requirements = ['required_experience_years' => 3, 'required_qualifications' => 'Bachelor degree', 'required_skills' => 'Excel']): RecruitmentApplication
{
    Schema::disableForeignKeyConstraints();
    $email = fake()->unique()->safeEmail();
    $applicant = RecruitmentApplicant::query()->create(['full_name' => 'Rana Haddad', 'email_normalized' => $email, 'phone_normalized' => '963955000111', 'source' => 'public']);
    $application = RecruitmentApplication::query()->create([
        'applicant_id' => $applicant->id, 'campaign_id' => 1, 'vacancy_id' => 1, 'form_version_id' => 1,
        'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now(),
    ]);
    Schema::enableForeignKeyConstraints();

    $version = (new RecruitmentRequestVersion)->setRelation('positionDetail', new RecruitmentRequestPositionDetail($requirements));
    $vacancy = (new Vacancy)->setRelation('createdFromRequest', (new RecruitmentRequest)->setRelation('latestVersion', $version));

    return $application->setRelation('campaign', (new HiringCampaign)->setRelation('vacancy', $vacancy))->setRelation('applicant', $applicant);
}

test('only education, experience and skills leave the server, and the answer decides nothing', function () {
    CvScreeningAgent::fake([json_encode(['score' => 82, 'suggestion' => 'shortlist', 'reason_code' => null, 'summary' => 'خبرة خمس سنوات.', 'strengths' => ['Excel'], 'gaps' => []], JSON_UNESCAPED_UNICODE)]);
    $application = screeningApplication();

    $screening = app(RecruitmentAiScreeningService::class)->screen($application, null, SCREENING_CV);

    expect($screening->status)->toBe(RecruitmentAiScreening::COMPLETED)
        ->and([$screening->score, $screening->suggestion])->toBe([82, RecruitmentAiScreening::SUGGEST_SHORTLIST])
        ->and($screening->strengths_json)->toBe(['Excel'])
        ->and($application->decisions()->count())->toBe(0);

    CvScreeningAgent::assertPrompted(function ($prompt): bool {
        foreach (['Rana', 'Haddad', 'rana.haddad', '955 000 111', 'Hamidiya', 'linkedin'] as $personal) {
            expect($prompt->prompt)->not->toContain($personal);
        }

        return str_contains($prompt->prompt, 'Case worker') && str_contains($prompt->prompt, 'Skills required: Excel');
    });
});

test('the score band overrules a bolder answer, and a reject always names a known reason', function () {
    CvScreeningAgent::fake([json_encode(['score' => 20, 'suggestion' => 'shortlist', 'reason_code' => 'other'])]);

    $screening = app(RecruitmentAiScreeningService::class)->screen(screeningApplication(), null, SCREENING_CV);

    expect($screening->suggestion)->toBe(RecruitmentAiScreening::SUGGEST_REJECT)
        ->and($screening->reason_code)->toBe(RecruitmentAiScreeningService::FALLBACK_REASON);
});

test('a provider failure or an unreadable answer is stored as failed, not guessed', function (Closure|string $answer) {
    CvScreeningAgent::fake([$answer]);

    $screening = app(RecruitmentAiScreeningService::class)->screen(screeningApplication(), null, SCREENING_CV);

    expect($screening->status)->toBe(RecruitmentAiScreening::FAILED)->and($screening->score)->toBeNull();
})->with([
    'no json' => 'I think this candidate is good.',
    'provider down' => fn () => fn () => throw new RuntimeException('down'),
]);

test('nothing is sent when screening is off or the vacancy asks for nothing', function () {
    CvScreeningAgent::fake()->preventStrayPrompts();

    config(['recruitment.ai_screening.enabled' => false]);
    expect(app(RecruitmentAiScreeningService::class)->screen(screeningApplication(), null, SCREENING_CV))->toBeNull();

    config(['recruitment.ai_screening.enabled' => true]);
    expect(app(RecruitmentAiScreeningService::class)->screen(screeningApplication([]), null, SCREENING_CV)->status)->toBe(RecruitmentAiScreening::SKIPPED);
});

test('the match score blends 60 AI and 40 rules, and the rules score stands alone without AI', function () {
    $score = app(MatchScore::class);

    expect($score->blend(50, 100))->toBe(80)
        ->and($score->blend(50, null))->toBe(50);
});
