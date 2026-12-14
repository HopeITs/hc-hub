<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\Cv\CvAnalyzer;
use Modules\Hr\Actions\Recruitment\Cv\MatchScore;
use Modules\Hr\Actions\Recruitment\RecruitmentApplicationFlagService;
use Modules\Hr\Actions\Recruitment\RecruitmentApplicationFormService;
use Modules\Hr\Actions\Recruitment\RecruitmentApprovalService;
use Modules\Hr\Actions\Recruitment\RecruitmentEvaluationIndicators;
use Modules\Hr\Actions\Recruitment\RecruitmentInterviewEvaluationService;
use Modules\Hr\Actions\Recruitment\RecruitmentJobPostService;
use Modules\Hr\Actions\Recruitment\RecruitmentRequestChangeClassifier;
use Modules\Hr\Actions\Recruitment\RecruitmentRequestDraftService;
use Modules\Hr\Actions\Recruitment\RecruitmentRequestSubmissionService;
use Modules\Hr\Enums\Currency;
use Modules\Hr\Enums\HiringCampaignStatus;
use Modules\Hr\Enums\RecruitmentRequestMode;
use Modules\Hr\Enums\RecruitmentRequestType;
use Modules\Hr\Enums\RecruitmentScopeType;
use Modules\Hr\Enums\SalaryPer;
use Modules\Hr\Enums\WorkflowStepKey;
use Modules\Hr\Models\ApplicationForm;
use Modules\Hr\Models\ApplicationFormVersion;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\JobLevel;
use Modules\Hr\Models\JobPost;
use Modules\Hr\Models\JobPostVersion;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\PublicRecruitmentLink;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentCvAnalysis;
use Modules\Hr\Models\RecruitmentEvaluationIndicator;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentInterviewEvaluation;
use Modules\Hr\Models\RecruitmentInterviewParticipant;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentWorkflowDefinition;
use Modules\Hr\Models\RecruitmentWorkflowInstanceStep;
use Modules\Hr\Models\RecruitmentWorkflowStep;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\Access;
use Modules\Hr\Support\Recruitment\RecruitmentBootstrap;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/*
| The hiring-meeting changes of December 2026: the job ad is "We Are Hiring",
| the city and the job title; a vacancy names a few keywords; candidates are
| marked on evaluation indicators; and every CV application carries a match
| score the applicants list sorts on.
*/

beforeEach(function () {
    $this->travelTo('2026-11-24 10:00:00');

    // The recruitment settings and bindings load once per PHP process.
    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
    if (! app()->bound('hr.recruitment.leave-balances')) {
        (new ReflectionProperty(RecruitmentBootstrap::class, 'booted'))->setValue(null, false);
        RecruitmentBootstrap::boot();
    }

    foreach (['recruitment-requests.view', 'recruitment-requests.manage', 'recruitment-requests.submit', 'recruitment-requests.submit-without-manager'] as $name) {
        Permission::findOrCreate($name, 'web');
    }
    Role::findOrCreate('manager', 'web')->givePermissionTo('recruitment-requests.view', 'recruitment-requests.manage', 'recruitment-requests.submit');

    $this->trial = ContractType::query()->find(3)
        ?? ContractType::factory()->create(['id' => 3, 'name_en' => 'Trial Volunteer Contract']);
    $this->trial->forceFill(['name_en' => 'Trial Volunteer Contract'])->save();

    $this->city = City::factory()->create(['name_en' => 'Homs', 'name_ar' => 'حمص']);
    $this->program = Program::factory()->unassigned()->create();
    $position = fn (array $attributes): Position => Position::factory()->create([
        'program_id' => $this->program->id,
        'city_id' => $this->city->id,
        'is_active' => true,
        ...$attributes,
    ]);

    $this->managerPosition = $position(['job_level_id' => JobLevel::factory()->create(['grade' => 5])->id, 'max_emp' => 1, 'exist_emp' => 1]);
    $this->target = $position(['title_en' => 'IT Specialist', 'title_ar' => 'اختصاصي تقنية معلومات', 'direct_manager_id' => $this->managerPosition->id, 'max_emp' => 1, 'exist_emp' => 0]);

    $managerEmployee = Employee::factory()->create(['is_active' => true]);
    Contract::factory()->create([
        'employee_id' => $managerEmployee->id,
        'position_id' => $this->managerPosition->id,
        'contract_type_id' => $this->trial->id,
        'is_active' => true,
    ]);
    $this->requester = User::factory()->role('manager')->create(['employee_id' => $managerEmployee->id]);
    $this->requester->givePermissionTo('recruitment-requests.submit-without-manager');

    $this->hr = User::factory()->role('HR-SYR')->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);

    $definition = RecruitmentWorkflowDefinition::query()->forceCreate([
        'name' => 'Fill vacancy',
        'request_type' => RecruitmentRequestType::FillVacancy->value,
        'is_active' => true,
        'created_by_user_id' => $this->hr->id,
    ]);
    $version = $definition->versions()->forceCreate([
        'version_no' => 1, 'rules_json' => [], 'is_active' => true, 'published_at' => now(),
    ]);
    RecruitmentWorkflowStep::query()->forceCreate([
        'definition_version_id' => $version->id,
        'step_order' => 1,
        'step_key' => WorkflowStepKey::GovernorateHrApproval->value,
        'role_key' => 'HR',
        'scope_rule' => RecruitmentScopeType::City->value,
        'required_condition_json' => ['modes' => [RecruitmentRequestMode::Normal->value]],
    ]);

    Role::findOrCreate('super-admin', 'web');
    $this->admin = User::factory()->create();
    $this->admin->syncRoles(['super-admin']);
    $this->admin->forceFill(['active_role_id' => Role::findByName('super-admin', 'web')->id])->save();
    Access::flush();

    $this->payload = fn (array $overrides = []): array => [
        'request_type' => RecruitmentRequestType::FillVacancy->value,
        'position_id' => $this->target->id,
        'recruitment_reason' => 'operational_need',
        'priority' => 'normal',
        'volunteer_type' => 'onsite',
        'weekly_hours' => 20,
        'needed_by_date' => '2026-12-01',
        'volunteer_period_start_date' => '2026-12-01',
        'volunteer_period_end_date' => '2027-02-28',
        'salary_amount' => 100,
        'currency' => Currency::USD->value,
        'salary_per' => SalaryPer::Month->value,
        'contract_type_id' => $this->trial->id,
        'detailed_explanation' => 'The seat is empty.',
        'volunteers_required' => 1,
        'vacancy_id' => null,
        'skills' => ['Excel'],
        ...$overrides,
    ];

    $this->draft = fn (array $overrides = []): RecruitmentRequest => app(RecruitmentRequestDraftService::class)
        ->create($this->requester, ($this->payload)($overrides));

    // The vacancy of an approved request: its position detail is the source of the ad.
    $this->approvedVacancy = function (array $overrides = []): Vacancy {
        $request = app(RecruitmentRequestSubmissionService::class)->submit($this->requester, ($this->draft)($overrides));
        $step = RecruitmentWorkflowInstanceStep::query()
            ->whereHas('workflowInstance', fn ($query) => $query->where('request_id', $request->id))
            ->firstOrFail();
        app(RecruitmentApprovalService::class)->approve($this->hr, $step, 1);

        return Vacancy::query()->where('created_from_request_id', $request->id)->firstOrFail();
    };

    $this->bareCampaign = fn (Vacancy $vacancy): HiringCampaign => HiringCampaign::query()->forceCreate([
        'vacancy_id' => $vacancy->id,
        'status' => HiringCampaignStatus::Open->value,
        'link_mode' => HiringCampaign::PUBLIC_OPEN,
        'ends_at' => '2026-12-31',
        'created_by_user_id' => $this->hr->id,
    ]);
});

// ---------------------------------------------------------------------
// M1: the job ad shows the city and the job title only
// ---------------------------------------------------------------------

test('the poster shows the city and the job title and no program line', function (string $format) {
    $svg = Blade::render('<x-hr::recruitment.job-post-svg :format="$format" city="Homs" job-title="IT Specialist" />', ['format' => $format]);

    expect($svg)->toContain('HOMS')->toContain('IT Specialist')->toContain('data-city-text')
        ->not->toContain('data-program-text');
})->with(['story', 'post']);

test('the ad editor opens with the city and job title and publishes without a program or a body', function () {
    $vacancy = ($this->approvedVacancy)();
    $vacancy->createdFromRequest->latestVersion->positionDetail->forceFill(['required_skills' => "Networking\nExcel", 'required_experience_years' => 2])->save();
    $campaign = ($this->bareCampaign)($vacancy);

    $source = app(RecruitmentJobPostService::class)->sourceValues($campaign);
    expect($source['program'])->toBe('')->and($source['body_en'])->toBe('')->and($source['body_ar'])->toBe('')
        ->and($source['city'])->toBe('HOMS')->and($source['job_title'])->toBe('IT Specialist');

    Livewire::actingAs($this->admin)
        ->test('hr::recruitment.campaigns.job-post', ['campaignId' => $campaign->id])
        ->assertSet('city', 'HOMS')
        ->assertSet('jobTitle', 'IT Specialist')
        ->assertDontSeeHtml('data-program-text')
        ->call('publish')
        ->assertHasNoErrors()
        ->assertSet('versionStatus', 'published');

    $published = $campaign->fresh()->jobPost->currentVersion;
    expect($published->public_payload_json['program'])->toBe('')
        ->and($published->public_payload_json['job_title'])->toBe('IT Specialist')
        ->and((string) $published->body_en)->toBe('')
        ->and((string) $published->body_ar)->toBe('');
});

test('a draft body the generator wrote is blanked when the editor opens, a typed one is kept', function (string $body, bool $blanked) {
    $vacancy = ($this->approvedVacancy)();
    $vacancy->createdFromRequest->latestVersion->positionDetail->forceFill(['required_skills' => 'Networking'])->save();
    $campaign = ($this->bareCampaign)($vacancy);
    $post = JobPost::query()->forceCreate(['campaign_id' => $campaign->id, 'status' => 'draft', 'created_by_user_id' => $this->hr->id]);
    JobPostVersion::query()->forceCreate([
        'job_post_id' => $post->id, 'version_no' => 1, 'title_en' => "We're Hiring — IT Specialist", 'title_ar' => 'مطلوب متطوع — اختصاصي',
        'body_en' => $body, 'body_ar' => $body === '' ? '' : 'المهارات المطلوبة
Networking', 'status' => 'draft',
        'public_payload_json' => ['city' => 'HOMS', 'program' => 'DISC', 'job_title' => 'IT Specialist'],
    ]);

    $state = app(RecruitmentJobPostService::class)->openEditor($campaign, $this->hr);

    expect($state['values']['body_en'])->toBe($blanked ? '' : $body);
})->with([
    'the generated body' => ["Required skills\nNetworking", true],
    'a body HR typed' => ['Required skills
Networking and more', false],
]);

test('the careers page shows the heading, the job title and the city, and none of the removed details', function () {
    $vacancy = ($this->approvedVacancy)();
    $vacancy->createdFromRequest->latestVersion->positionDetail->forceFill(['main_duties' => 'Maintain the network racks.', 'required_qualifications' => 'A degree in networking.', 'weekly_hours' => 37])->save();
    $campaign = ($this->bareCampaign)($vacancy);

    $post = JobPost::query()->forceCreate(['campaign_id' => $campaign->id, 'status' => 'published', 'created_by_user_id' => $this->hr->id]);
    $postVersion = JobPostVersion::query()->forceCreate([
        'job_post_id' => $post->id, 'version_no' => 1, 'title_en' => "We're Hiring — IT Specialist", 'title_ar' => 'مطلوب متطوع — اختصاصي تقنية معلومات',
        'body_en' => 'Join the DISC team.', 'body_ar' => '', 'status' => 'published', 'published_at' => now(),
        'public_payload_json' => ['city' => 'HOMS', 'program' => 'DISC', 'job_title' => 'IT Specialist'],
    ]);
    $post->forceFill(['current_version_id' => $postVersion->id])->save();
    $form = ApplicationForm::query()->forceCreate(['campaign_id' => $campaign->id, 'status' => 'published', 'created_by_user_id' => $this->hr->id]);
    $formVersion = ApplicationFormVersion::query()->forceCreate([
        'application_form_id' => $form->id, 'version_no' => 1, 'fields_json' => app(RecruitmentApplicationFormService::class)->defaultFields(),
        'status' => 'published', 'published_at' => now(),
    ]);
    $form->forceFill(['current_version_id' => $formVersion->id])->save();
    $token = str_repeat('b2', 32);
    PublicRecruitmentLink::query()->forceCreate([
        'campaign_id' => $campaign->id, 'job_post_version_id' => $postVersion->id, 'form_version_id' => $formVersion->id,
        'token_hash' => hash('sha256', $token), 'status' => PublicRecruitmentLink::STATUS_ACTIVE,
        'expires_at' => now()->addMonth(), 'created_by_user_id' => $this->hr->id,
    ]);

    $this->withoutVite()->get(route('hr.careers.show', ['token' => $token, 'lang' => 'en']))
        ->assertOk()
        ->assertSee(__('hr_recruitment.careers.we_are_hiring', [], 'en'))
        ->assertSeeHtml('data-careers-job-title')
        ->assertSee('IT Specialist')
        ->assertSeeHtml('data-careers-city')
        ->assertSee('Homs')
        ->assertDontSee('DISC')
        ->assertDontSee('Join the DISC team.')
        ->assertDontSee('Maintain the network racks.')
        ->assertDontSee('A degree in networking.')
        ->assertDontSee('2026-12-31')
        ->assertDontSee('Working hours');

    $this->withoutVite()->get(route('hr.careers.show', ['token' => $token, 'lang' => 'ar']))
        ->assertOk()
        ->assertSee(__('hr_recruitment.careers.we_are_hiring', [], 'ar'))
        ->assertSee('اختصاصي تقنية معلومات')
        ->assertSee('حمص');
});

// ---------------------------------------------------------------------
// M4 step 1: limited keywords on the recruitment request
// ---------------------------------------------------------------------

test('keywords are trimmed, deduplicated and frozen one per line into the required skills', function () {
    $request = ($this->draft)(['skills' => ['  Excel ', 'excel', '', 'Working   with children']]);

    expect($request->draft_payload_json['skills'])->toBe(['Excel', 'Working with children']);

    $vacancy = ($this->approvedVacancy)(['skills' => ['Excel', 'Accounting']]);

    expect($vacancy->createdFromRequest->latestVersion->positionDetail->required_skills)->toBe("Excel\nAccounting");
});

test('a request needs at least one keyword, and too many or too long ones are refused', function () {
    expect(fn () => ($this->draft)(['skills' => []]))->toThrow(ValidationException::class);

    $limit = (int) config('recruitment.cv.max_keywords');
    $tooMany = array_map(fn (int $i): string => "keyword {$i}", range(1, $limit + 1));

    expect(fn () => ($this->draft)(['skills' => $tooMany]))->toThrow(ValidationException::class);
    expect(fn () => ($this->draft)(['skills' => [str_repeat('x', 61)]]))->toThrow(ValidationException::class);
    expect(($this->draft)(['skills' => array_slice($tooMany, 0, $limit)])->draft_payload_json['skills'])->toHaveCount($limit);
});

test('a change to the keywords is a descriptive change shown as a list', function () {
    $classifier = app(RecruitmentRequestChangeClassifier::class);
    $changes = $classifier->payloadChanges(['skills' => ['Excel']], ['skills' => ['Excel', 'Accounting']]);

    expect($changes['skills'])->toBe(['category' => RecruitmentRequestChangeClassifier::DESCRIPTIVE, 'from' => 'Excel', 'to' => 'Excel, Accounting'])
        ->and($classifier->payloadChanges(['skills' => ['A', 'B']], ['skills' => ['A', 'B']]))->toBe([]);
});

test('the CV analysis reads no more keywords than the limit', function () {
    $analyzer = app(CvAnalyzer::class);
    $required = implode("\n", array_map(fn (int $i): string => "skill{$i}", range(1, 20)));
    $text = implode(' ', array_map(fn (int $i): string => "skill{$i}", range(1, 20)));

    $comparison = $analyzer->compare($text, $analyzer->facts($text), null, null, $required);

    expect($comparison['skills']['total'])->toBe(15)->and(CvAnalyzer::VERSION)->toBe('2');
});

// ---------------------------------------------------------------------
// M4 steps 2-3: the stored match score
// ---------------------------------------------------------------------

/** @return array<string, array<string, mixed>> */
function matchComparison(int $matched, int $total, string $experience, string $education): array
{
    return [
        'experience' => ['outcome' => $experience],
        'education' => ['outcome' => $education],
        'skills' => ['outcome' => 'assessed', 'matched' => $matched, 'total' => $total, 'items' => []],
    ];
}

test('the match score weighs keywords 70 and experience and education 15 each', function () {
    $score = app(MatchScore::class);

    expect($score->fromComparison(matchComparison(4, 4, 'met', 'met')))->toBe(100)
        ->and($score->fromComparison(matchComparison(0, 4, 'not_met', 'not_met')))->toBe(0)
        ->and($score->fromComparison(matchComparison(2, 4, 'met', 'not_met')))->toBe(50)
        ->and($score->fromComparison(matchComparison(4, 4, 'not_met', 'unknown')))->toBe(70);
});

test('a facet the request did not ask for drops out and shares its weight', function () {
    $score = app(MatchScore::class);

    expect($score->fromComparison(matchComparison(1, 2, 'not_applicable', 'met')))->toBe((int) round(100 * (70 * 0.5 + 15) / 85));

    $noKeywords = matchComparison(0, 0, 'met', 'not_met');
    $noKeywords['skills'] = ['outcome' => 'not_applicable', 'items' => []];
    expect($score->fromComparison($noKeywords))->toBe(50);

    $noLevel = matchComparison(1, 1, 'met', 'met');
    $noLevel['education'] = ['outcome' => 'unknown', 'requirement' => 'Good character'];
    expect($score->fromComparison($noLevel))->toBe(100)
        ->and($score->fromComparison(['experience' => ['outcome' => 'not_applicable'], 'education' => ['outcome' => 'not_applicable'], 'skills' => ['outcome' => 'not_applicable']]))->toBeNull()
        ->and($score->fromComparison(null))->toBeNull();
});

test('the weights follow the configuration', function () {
    config(['recruitment.cv.score_weights' => ['keywords' => 100, 'experience' => 0, 'education' => 0]]);

    expect(app(MatchScore::class)->fromComparison(matchComparison(1, 4, 'met', 'met')))->toBe(25);
});

/** An application with bare rows around it (the behaviour under test reads a few columns). */
function scoredApplication(string $name, ?int $score = null, ?HiringCampaign $campaign = null): RecruitmentApplication
{
    Schema::disableForeignKeyConstraints();
    $email = fake()->unique()->safeEmail();
    $applicant = RecruitmentApplicant::query()->create(['full_name' => $name, 'email_normalized' => $email, 'source' => 'public']);
    $application = RecruitmentApplication::query()->create([
        'applicant_id' => $applicant->id, 'campaign_id' => $campaign?->id ?? 1, 'vacancy_id' => $campaign?->vacancy_id ?? 1, 'form_version_id' => 1,
        'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now(),
    ]);
    Schema::enableForeignKeyConstraints();
    $application->forceFill(['match_score' => $score])->save();

    return $application;
}

test('refreshing the score reads the latest completed analysis and stores the score version', function () {
    $application = scoredApplication('Rana Haddad');

    expect(app(MatchScore::class)->refresh($application))->toBe(0)
        ->and($application->fresh()->match_score)->toBe(0);

    Schema::disableForeignKeyConstraints();
    RecruitmentCvAnalysis::query()->forceCreate([
        'file_id' => 1, 'application_id' => $application->id, 'status' => RecruitmentCvAnalysis::COMPLETED,
        'comparison_json' => matchComparison(2, 3, 'met', 'met'), 'analyzer_version' => '2', 'analyzed_at' => now(),
    ]);
    Schema::enableForeignKeyConstraints();

    // 70 x 2/3 + 15 + 15 = 77
    expect(app(MatchScore::class)->refresh($application))->toBe(77);
    $stored = $application->fresh();
    expect($stored->match_score)->toBe(77)
        ->and($stored->match_score_version)->toBe(config('recruitment.cv.score_version'))
        ->and($stored->match_scored_at)->not->toBeNull();
});

test('the applicants list shows the score, sorts on it and filters by band', function () {
    $campaign = ($this->bareCampaign)(($this->approvedVacancy)());

    foreach (['Low Lina' => 20, 'High Hadi' => 90, 'Mid Maya' => 60, 'None Nour' => null] as $name => $score) {
        scoredApplication($name, $score, $campaign);
    }

    Livewire::actingAs($this->admin)->test('hr::recruitment.applicants.index')
        ->assertSee(__('hr_recruitment.applicant_ui.match.column'))
        ->call('sortBy', 'match')
        ->assertSet('sort', 'match')
        ->assertSeeInOrder(['High Hadi', 'Mid Maya', 'Low Lina'])
        ->call('sortBy', 'match')
        ->assertSeeInOrder(['Low Lina', 'Mid Maya', 'High Hadi'])
        ->set('match', 'high')
        ->assertSee('High Hadi')->assertDontSee('Mid Maya')->assertDontSee('Low Lina')
        ->set('match', 'unscored')
        ->assertSee('None Nour')->assertDontSee('High Hadi');
});

// ---------------------------------------------------------------------
// M6: candidate evaluation indicators
// ---------------------------------------------------------------------

function indicatorKeys(Position $position): array
{
    return app(RecruitmentEvaluationIndicators::class)->forPosition($position)->pluck('key')->all();
}

test('the Center Keeper indicators apply by title, and an explicit title list overrides the default', function () {
    $position = new Position(['title_en' => ' CENTER KEEPER ', 'title_ar' => 'مدبرة مركز']);
    $position->setRelation('jobLevel', null);

    expect(indicatorKeys($position))->toContain('safety');

    config(['recruitment.no_application_position_titles' => []]);
    expect(indicatorKeys($position))->not->toContain('safety');

    config(['recruitment.no_application_position_titles' => ['Site Steward']]);
    $position->title_en = 'site steward';
    expect(indicatorKeys($position))->toContain('safety');
});

test('the indicators of a position combine the general, leadership, programme and department sets', function () {
    $position = new Position(['title_en' => 'Officer', 'department_id' => 1]);
    $position->setRelation('jobLevel', (new JobLevel)->forceFill(['grade' => 3]));

    expect(indicatorKeys($position))->toContain('leadership')->toContain('confidentiality');

    $programme = Program::factory()->unassigned()->create();
    RecruitmentEvaluationIndicator::factory()->create(['key' => 'test_child_protection', 'scope' => 'programme', 'program_id' => $programme->id, 'sort_order' => 100]);
    $position->program_id = $programme->id;

    expect(indicatorKeys($position))->toContain('test_child_protection')->not->toContain('confidentiality');

    $position->program_id = null;
    $position->department_id = null;
    $position->setRelation('jobLevel', null);
    RecruitmentEvaluationIndicator::query()->where('key', 'availability')->update(['is_active' => false]);

    expect(indicatorKeys($position))->toBe(['mission_alignment', 'effective_communication', 'willingness_to_learn', 'technical_skills']);
});

test('the catalogue page needs the indicators permission and saves a new indicator', function () {
    Livewire::actingAs(User::factory()->create())->test('hr::recruitment.indicators.evaluation-catalogue')->assertForbidden();

    Livewire::actingAs($this->admin)->test('hr::recruitment.indicators.evaluation-catalogue')
        ->assertOk()
        ->assertSee('Mission alignment')
        ->set('labelEn', 'Test indicator')
        ->set('labelAr', 'مؤشر اختبار')
        ->set('sortOrder', 42)
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('recruitment_evaluation_indicators', ['label_en' => 'Test indicator', 'scope' => 'general', 'sort_order' => 42]);
});

/** A held interview of a real position, with one reviewer on it; returns [interview, reviewer, application, requester]. */
function indicatorInterview(Position $position, string $role = 'interviewer'): array
{
    Schema::disableForeignKeyConstraints();
    $reviewer = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);
    $requester = User::factory()->create();
    $request = RecruitmentRequest::query()->create(['request_number' => 'RR-'.fake()->unique()->numerify('####'), 'requester_user_id' => $requester->id, 'request_type' => 1]);
    $vacancy = Vacancy::query()->create(['position_id' => $position->id, 'created_from_request_id' => $request->id, 'needed_count' => 1, 'open_at' => now()]);
    $email = fake()->unique()->safeEmail();
    $applicant = RecruitmentApplicant::query()->create(['full_name' => 'Nour Haddad', 'email_normalized' => $email, 'source' => 'public']);
    $application = RecruitmentApplication::query()->create([
        'applicant_id' => $applicant->id, 'campaign_id' => 1, 'vacancy_id' => $vacancy->id, 'form_version_id' => 1,
        'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now(),
    ]);
    $interview = RecruitmentInterview::query()->create([
        'application_id' => $application->id, 'interview_type' => 'first', 'status' => 'completed',
        'scheduled_at' => now()->subHours(2), 'ends_at' => now()->subHour(), 'location_type' => 'online', 'created_by_user_id' => $reviewer->id,
    ]);
    RecruitmentInterviewParticipant::query()->create(['interview_id' => $interview->id, 'user_id' => $reviewer->id, 'role' => $role]);
    Schema::enableForeignKeyConstraints();

    return [$interview, $reviewer, $application, $requester];
}

test('a reviewer marks the indicators, a red one needs its note, and a rename keeps the label the mark was given under', function () {
    [$interview, $reviewer] = indicatorInterview($this->target);
    $service = app(RecruitmentInterviewEvaluationService::class);

    // The form lists every indicator that applies to the position, not yet observed.
    Livewire::actingAs($reviewer)->test('hr::recruitment.interviews.show', ['interviewId' => $interview->id])
        ->assertSet('indicatorAnswers.mission_alignment.mark', 'not_observed')
        ->assertSee('Mission alignment')
        ->set('indicatorAnswers.mission_alignment.mark', 'red')
        ->call('saveEvaluation')
        ->assertHasErrors(['indicatorAnswers.mission_alignment.note'])
        ->set('indicatorAnswers.mission_alignment.note', 'Needs clarification')
        ->set('notes', '  trimmed note  ')
        ->call('saveEvaluation')
        ->assertHasNoErrors();

    $evaluation = RecruitmentInterviewEvaluation::query()->sole();
    expect($evaluation->indicator_answers['mission_alignment']['mark'])->toBe('red')
        ->and($evaluation->indicator_answers['availability']['mark'])->toBe('not_observed')
        ->and($evaluation->notes)->toBe('trimmed note')
        ->and($evaluation->revisions()->sole()->indicator_answers)->toEqual($evaluation->indicator_answers);

    RecruitmentEvaluationIndicator::query()->where('key', 'mission_alignment')->update(['label_en' => 'Renamed mission alignment']);
    $evaluation = $service->submit($reviewer, $interview->fresh(), [
        'indicatorAnswers' => ['mission_alignment' => ['mark' => 'red', 'note' => 'Needs clarification']],
        'notes' => 'Second revision',
    ], $evaluation->version);

    expect($evaluation->version)->toBe(2)
        ->and($evaluation->indicator_answers['mission_alignment']['label_en'])->toBe('Mission alignment')
        ->and($evaluation->revisions()->latest('version')->first()->indicator_answers['mission_alignment']['label_en'])->toBe('Mission alignment');
});

test('an indicator outside the position is refused', function () {
    [$interview, $reviewer] = indicatorInterview($this->target);

    expect(fn () => app(RecruitmentInterviewEvaluationService::class)->submit($reviewer, $interview, [
        'indicatorAnswers' => ['safety' => ['mark' => 'green', 'note' => '']],
    ], null))->toThrow(ValidationException::class);

    expect(RecruitmentInterviewEvaluation::query()->count())->toBe(0);
});

test('an evaluation written in the old recommendation format stays visible and read-only', function () {
    [$interview, $reviewer, $application] = indicatorInterview($this->target);
    RecruitmentInterviewEvaluation::query()->forceCreate([
        'interview_id' => $interview->id, 'reviewer_user_id' => $reviewer->id, 'recommendation' => 'yes',
        'pros' => 'Legacy assessment content', 'version' => 1, 'submitted_at' => now(),
    ]);

    Livewire::actingAs($reviewer)->test('hr::recruitment.interviews.show', ['interviewId' => $interview->id])
        ->assertSee(__('hr_recruitment.evaluation_indicators.legacy'))
        ->assertSee('Legacy assessment content')
        ->call('saveEvaluation')
        ->assertHasErrors('evaluation');

    expect(app(RecruitmentInterviewEvaluationService::class)->indicatorTotals($application))
        ->toBe(['green_count' => 0, 'red_count' => 0, 'red_in_general' => false]);
});

test('the interview page and the totals count the reviewers marks and HR flags per indicator', function () {
    [$interview, $reviewerA, $application, $requester] = indicatorInterview($this->target);
    $reviewerB = User::factory()->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);
    RecruitmentInterviewParticipant::query()->create(['interview_id' => $interview->id, 'user_id' => $reviewerB->id, 'role' => 'interviewer']);
    $service = app(RecruitmentInterviewEvaluationService::class);

    $service->submit($reviewerA, $interview, ['indicatorAnswers' => ['mission_alignment' => ['mark' => 'green', 'note' => '']], 'notes' => 'Strong fit'], null);
    $service->submit($reviewerB, $interview, ['indicatorAnswers' => ['mission_alignment' => ['mark' => 'red', 'note' => 'Doubts']]], null);

    Gate::before(fn () => true);
    app(RecruitmentApplicationFlagService::class)->create($this->hr, $application, 'green', 'mission_alignment', 'HR reference check');

    expect($service->indicatorTotals($application))->toBe(['green_count' => 2, 'red_count' => 1, 'red_in_general' => true]);

    app()->setLocale('ar');
    $arabic = RecruitmentEvaluationIndicator::query()->where('key', 'mission_alignment')->value('label_ar');

    // The requester of the position reads every reviewer's marks, per indicator, with a total.
    Livewire::actingAs($requester)->test('hr::recruitment.interviews.show', ['interviewId' => $interview->id])
        ->assertSee($arabic)
        ->assertSee('Doubts')
        ->assertSee(__('hr_recruitment.evaluation_indicators.total'));
});

test('an HR flag names an indicator of the position, and a red one needs a note', function () {
    [, , $application] = indicatorInterview($this->target);
    $flags = app(RecruitmentApplicationFlagService::class);
    Gate::before(fn () => true);

    expect(fn () => $flags->create($this->hr, $application, 'red', 'mission_alignment', ''))->toThrow(ValidationException::class);
    expect(fn () => $flags->create($this->hr, $application, 'green', 'safety', ''))->toThrow(ValidationException::class);

    $flag = $flags->create($this->hr, $application, 'red', 'mission_alignment', 'Needs an HR follow-up.');

    expect($flag->indicator_snapshot['key'])->toBe('mission_alignment')
        ->and($flag->note)->toBe('Needs an HR follow-up.')
        ->and($flag->reasonLabel())->toBe('Mission alignment');
});
