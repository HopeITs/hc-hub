<?php

use App\Models\Role;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Enums\HiringCampaignStatus;
use Modules\Hr\Enums\RecruitmentApplicationStatus as Status;
use Modules\Hr\Enums\RecruitmentInterviewStatus;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\Access;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * hc-hr M4/M5/M7 screens, ported 2026-12-13: HR adds the candidates of a
 * campaign with no application form, a tie-break draft waits on the board and
 * opens on the form for its first slot, and the campaign page reports what the
 * automatic shortlist did.
 */
beforeEach(function () {
    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
    RecruitmentConfig::load();

    Role::findOrCreate('super-admin', 'web');
    $this->hr = User::factory()->create();
    $this->hr->syncRoles(['super-admin']);
    $this->hr->forceFill(['active_role_id' => Role::findByName('super-admin', 'web')->id])->save();
    Access::flush();
});

function screensCampaign(User $by, array $attributes = []): HiringCampaign
{
    Schema::disableForeignKeyConstraints();
    $request = RecruitmentRequest::query()->forceCreate([
        'request_number' => 'REQ-'.strtoupper(uniqid()), 'requester_user_id' => $by->id, 'request_type' => 1, 'mode' => 1, 'status' => 1,
    ]);
    $vacancy = Vacancy::query()->forceCreate([
        'position_id' => 1, 'created_from_request_id' => $request->id, 'status' => 'open', 'needed_count' => 1, 'filled_count' => 0, 'open_at' => now(),
    ]);
    $campaign = HiringCampaign::query()->forceCreate([
        'vacancy_id' => $vacancy->id, 'status' => HiringCampaignStatus::Open->value, 'link_mode' => 'public',
        'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(10), 'created_by_user_id' => $by->id, ...$attributes,
    ]);
    Schema::enableForeignKeyConstraints();

    return $campaign;
}

test('HR adds a candidate to a campaign with no application form, straight onto the shortlist', function () {
    $campaign = screensCampaign($this->hr, ['link_mode' => 'no_application']);
    $other = screensCampaign($this->hr);

    Livewire::actingAs($this->hr)->test('hr::recruitment.applicants.index', ['campaign' => (string) $other->id])
        ->assertDontSeeHtml('data-add-candidate');

    Livewire::actingAs($this->hr)->test('hr::recruitment.applicants.index')
        ->set('campaign', (string) $campaign->id)
        ->assertSeeHtml('data-add-candidate')
        ->call('openAddCandidate')
        ->set('candidateName', 'Rana Haddad')
        ->set('candidatePhone', '09')
        ->call('saveCandidate')
        ->assertHasErrors('candidatePhone')
        ->set('candidatePhone', '0944 123 456')
        ->call('saveCandidate')
        ->assertHasNoErrors()
        ->assertSet('showAddCandidate', false);

    $application = RecruitmentApplication::query()->where('campaign_id', $campaign->id)->sole();
    expect($application->status)->toBe(Status::Shortlisted)
        ->and($application->applicant->full_name)->toBe('Rana Haddad');
});

test('a tie-break draft waits on the board and opens on the form for its first slot', function () {
    $campaign = screensCampaign($this->hr);
    Schema::disableForeignKeyConstraints();
    $applicant = RecruitmentApplicant::query()->create(['full_name' => 'Tied Candidate', 'email_normalized' => 'tied@example.test', 'source' => 'public']);
    $application = RecruitmentApplication::query()->create([
        'applicant_id' => $applicant->id, 'campaign_id' => $campaign->id, 'vacancy_id' => $campaign->vacancy_id, 'form_version_id' => 1,
        'public_link_id' => 1, 'email_normalized' => 'tied@example.test', 'submitted_at' => now()->subDay(), 'status' => Status::Interviewed,
    ]);
    $draft = RecruitmentInterview::query()->forceCreate([
        'application_id' => $application->id, 'status' => RecruitmentInterviewStatus::AwaitingScheduling,
        'tie_break_round' => 1, 'created_by_user_id' => $this->hr->id,
    ]);
    Schema::enableForeignKeyConstraints();

    Livewire::actingAs($this->hr)->test('hr::recruitment.interviews.index', ['view' => 'board'])
        ->assertSeeHtml('data-test="board-awaiting-scheduling"')
        ->assertSee('Tied Candidate');

    Livewire::actingAs($this->hr)->test('hr::recruitment.interviews.show', ['interviewId' => $draft->id])
        ->assertOk()
        ->assertSee(__('hr_recruitment.applicant_ui.interviews.draft.schedule'));

    Livewire::actingAs($this->hr)->test('hr::recruitment.interviews.form', ['interviewId' => $draft->id])
        ->assertSet('isDraft', true)
        ->assertSet('startsAt', '')
        ->assertSee(__('hr_recruitment.applicant_ui.interviews.draft.save'))
        ->assertDontSee(__('hr_recruitment.applicant_ui.interviews.reschedule_reason'));

    // A new interview for the same application opens the waiting draft instead.
    Livewire::actingAs($this->hr)->test('hr::recruitment.interviews.form', ['applicationId' => $application->id])
        ->assertRedirect(route('hr.recruitment.interviews.edit', ['interviewId' => $draft->id]));
});

test('the campaign page reports what the automatic shortlist did', function () {
    $campaign = screensCampaign($this->hr, [
        'status' => HiringCampaignStatus::Closed->value,
        'auto_shortlist_ran_at' => now(),
        'auto_shortlist_summary_json' => ['outcome' => 'ran', 'shortlisted' => 3, 'archived' => 7, 'limit' => 30, 'missing_cvs' => []],
    ]);

    Livewire::actingAs($this->hr)->test('hr::recruitment.campaigns.show', ['campaignId' => $campaign->id])
        ->assertSeeHtml('data-auto-shortlist')
        ->assertSee(__('hr_recruitment.campaign_ui.auto_shortlist.title'))
        ->assertSee(__('hr_recruitment.campaign_ui.auto_shortlist.ran_help', ['limit' => 30]));
});
