<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\HiringCampaignStatus;
use Modules\Hr\Enums\RecruitmentApplicationStatus;
use Modules\Hr\Enums\RecruitmentInterviewStatus;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\Access;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

beforeEach(function () {
    $this->travelTo('2026-12-16 10:00:00');

    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
    RecruitmentConfig::load();

    $role = Role::findOrCreate('super-admin', 'web');
    $this->hr = User::factory()->create(['active_role_id' => $role->id]);
    $this->hr->assignRole($role);
    Access::flush();

    $this->makeApplication = fn (?int $cityId = null, string $name = 'Calendar Candidate', string $status = RecruitmentApplicationStatus::Shortlisted): RecruitmentApplication => Schema::withoutForeignKeyConstraints(function () use ($cityId, $name, $status): RecruitmentApplication {
        $email = fake()->unique()->safeEmail();
        $request = RecruitmentRequest::query()->forceCreate([
            'request_number' => 'REQ-'.fake()->unique()->numerify('######'), 'scope_city_id' => $cityId, 'requester_user_id' => $this->hr->id, 'request_type' => 1, 'mode' => 1, 'status' => 1,
        ]);
        $vacancy = Vacancy::query()->forceCreate([
            'position_id' => 1, 'created_from_request_id' => $request->id, 'status' => 'open', 'needed_count' => 1, 'filled_count' => 0, 'open_at' => now(),
        ]);
        $campaign = HiringCampaign::query()->forceCreate([
            'vacancy_id' => $vacancy->id, 'status' => HiringCampaignStatus::Open->value, 'link_mode' => 'public',
            'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(10), 'created_by_user_id' => $this->hr->id,
        ]);
        $applicant = RecruitmentApplicant::query()->create(['full_name' => $name, 'email_normalized' => $email, 'source' => 'public']);

        return RecruitmentApplication::query()->create([
            'applicant_id' => $applicant->id, 'campaign_id' => $campaign->id, 'vacancy_id' => $vacancy->id, 'form_version_id' => 1,
            'public_link_id' => 1, 'email_normalized' => $email, 'submitted_at' => now()->subDay(),
            'status' => $status,
        ]);
    });

    $this->application = ($this->makeApplication)();
});

test('the calendar preselects only a valid day and leaves the time blank', function (mixed $date, string $expected) {
    Livewire::actingAs($this->hr)->withQueryParams(['date' => $date, 'from_calendar' => '1'])
        ->test('hr::recruitment.interviews.form', ['applicationId' => $this->application->id])
        ->assertSet('calendarDate', $expected)
        ->assertSet('calendarTime', '')
        ->assertSet('startsAt', '');
})->with([
    'future' => ['2027-01-03', '2027-01-03'],
    'today' => ['2026-12-16', '2026-12-16'],
    'past' => ['2026-12-15', ''],
    'nonexistent day' => ['2027-02-30', ''],
    'non-string value' => [['2027-01-03'], ''],
]);

test('cancel returns to the selected month only when opened from the calendar', function () {
    $form = 'hr::recruitment.interviews.form';
    $parameters = ['applicationId' => $this->application->id];
    $month = route('hr.recruitment.interviews.index', ['view' => 'calendar', 'calendarMonth' => '2027-01']);

    Livewire::actingAs($this->hr)->withQueryParams(['date' => '2027-01-03', 'from_calendar' => '1'])
        ->test($form, $parameters)->assertSeeHtml('href="'.e($month).'"');

    Livewire::actingAs($this->hr)->withQueryParams([])->test($form, $parameters)
        ->assertSeeHtml('href="'.route('hr.recruitment.applicants.show', ['applicantId' => $this->application->applicant_id]).'"')
        ->assertDontSeeHtml('href="'.e($month).'"');
});

test('saving returns to the saved interview month or the interview details', function (bool $fromCalendar) {
    $query = $fromCalendar ? ['date' => '2027-01-03', 'from_calendar' => '1'] : [];
    $form = Livewire::actingAs($this->hr)->withQueryParams($query)
        ->test('hr::recruitment.interviews.form', ['applicationId' => $this->application->id])
        ->set('locationValue', 'Meeting room')
        ->set('notifyCandidate', false);

    if ($fromCalendar) {
        $form->set('calendarDate', '2027-02-01')->set('calendarTime', '10:30');
    } else {
        $form->set('startsAt', '2027-02-01T10:30');
    }

    $form->call('save')->assertHasNoErrors();
    $interview = RecruitmentInterview::query()->where('application_id', $this->application->id)->sole();
    $form->assertRedirect($fromCalendar
        ? route('hr.recruitment.interviews.index', ['view' => 'calendar', 'calendarMonth' => '2027-02'])
        : route('hr.recruitment.interviews.show', ['interviewId' => $interview->id]));
})->with(['calendar' => [true], 'applicant' => [false]]);

test('the waiting interview draft receives the selected calendar day and return context', function () {
    $draft = RecruitmentInterview::query()->forceCreate([
        'application_id' => $this->application->id,
        'status' => RecruitmentInterviewStatus::AwaitingScheduling,
        'tie_break_round' => 1,
        'created_by_user_id' => $this->hr->id,
    ]);
    $query = ['date' => '2027-01-03', 'from_calendar' => '1'];

    Livewire::actingAs($this->hr)->withQueryParams($query)
        ->test('hr::recruitment.interviews.form', ['applicationId' => $this->application->id])
        ->assertRedirect(route('hr.recruitment.interviews.edit', ['interviewId' => $draft->id] + $query));

    Livewire::actingAs($this->hr)->withQueryParams($query)
        ->test('hr::recruitment.interviews.form', ['interviewId' => $draft->id])
        ->assertSet('isDraft', true)
        ->assertSet('calendarDate', '2027-01-03')
        ->assertSet('calendarTime', '')
        ->assertSet('fromCalendar', true);
});

test('only eligible dates expose booking actions and past days are rejected server side', function () {
    Livewire::actingAs($this->hr)->withQueryParams(['view' => 'calendar', 'calendarMonth' => '2026-12'])
        ->test('hr::recruitment.interviews.index')
        ->assertSeeHtml('data-desk-calendar-day-action="2026-12-16"')
        ->assertDontSeeHtml('data-desk-calendar-day-action="2026-12-15"')
        ->call('startScheduling', '2026-12-15')
        ->assertHasErrors('bookingDate')
        ->assertSet('showBookingPicker', false);
});

test('viewers without scheduling permission cannot open the picker', function () {
    $permission = Permission::findOrCreate('recruitment-applicants.view', 'web');
    $role = Role::findOrCreate('N07 reader', 'web');
    $role->givePermissionTo($permission);
    $reader = User::factory()->create(['active_role_id' => $role->id]);
    $reader->assignRole($role);

    Livewire::actingAs($reader)->withQueryParams(['view' => 'calendar'])
        ->test('hr::recruitment.interviews.index')
        ->assertDontSeeHtml('data-desk-calendar-day-action')
        ->call('startScheduling', '2026-12-16')
        ->assertForbidden();
});

test('the picker scopes both selects and opens the form for an eligible applicant', function () {
    $aleppo = City::factory()->create(['slug' => 'ALP']);
    $homs = City::factory()->create(['slug' => 'HMS']);
    $role = Role::findOrCreate('HR-ALP', 'web');
    foreach (['recruitment-applicants.view', 'recruitment-applicants.schedule-interviews'] as $name) {
        $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    $recruiter = User::factory()->create(['active_role_id' => $role->id]);
    $recruiter->assignRole($role);
    Access::flush();

    $local = ($this->makeApplication)($aleppo->id, 'Eligible Aleppo Candidate');
    $foreign = ($this->makeApplication)($homs->id, 'Hidden Homs Candidate');
    $rejected = ($this->makeApplication)($aleppo->id, 'Rejected Aleppo Candidate', RecruitmentApplicationStatus::Rejected);
    $page = Livewire::actingAs($recruiter)->withQueryParams(['view' => 'calendar', 'calendarMonth' => '2027-01'])
        ->test('hr::recruitment.interviews.index')
        ->call('startScheduling', '2027-01-03')
        ->assertSet('showBookingPicker', true)
        ->assertSee('#'.$local->campaign_id.' ·')
        ->assertDontSee('#'.$foreign->campaign_id.' ·')
        ->assertDontSee('#'.$rejected->campaign_id.' ·')
        ->set('bookingCampaign', (string) $local->campaign_id)
        ->assertSee('Eligible Aleppo Candidate')
        ->assertDontSee('Hidden Homs Candidate')
        ->set('bookingApplication', (string) $local->id);

    $page->call('continueScheduling')->assertRedirect(route('hr.recruitment.interviews.create', [
        'applicationId' => $local->id, 'date' => '2027-01-03', 'from_calendar' => 1,
    ]));

    Livewire::actingAs($recruiter)->withQueryParams(['view' => 'calendar', 'calendarMonth' => '2027-01'])
        ->test('hr::recruitment.interviews.index')
        ->call('startScheduling', '2027-01-03')
        ->set('bookingCampaign', (string) $foreign->campaign_id)
        ->set('bookingApplication', (string) $foreign->id)
        ->call('continueScheduling')
        ->assertNotFound();
});

test('a submitted applicant must belong to the selected campaign', function () {
    $other = ($this->makeApplication)();

    Livewire::actingAs($this->hr)->withQueryParams(['view' => 'calendar', 'calendarMonth' => '2027-01'])
        ->test('hr::recruitment.interviews.index')
        ->call('startScheduling', '2027-01-03')
        ->set('bookingCampaign', (string) $this->application->campaign_id)
        ->set('bookingApplication', (string) $other->id)
        ->call('continueScheduling')
        ->assertNotFound();
});
