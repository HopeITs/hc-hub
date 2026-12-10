<?php

use Illuminate\Database\Eloquent\Collection;
use Modules\Hr\Models\ApplicationFormVersion;
use Modules\Hr\Models\HiringCampaign;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\RecruitmentApplicant;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentApplicationAnswer;
use Modules\Hr\Models\RecruitmentCampaignInvite;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentInterviewNotice;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\Mail\RecruitmentCampaignInviteMail;
use Modules\Hr\Support\Recruitment\Mail\RecruitmentInterviewMail;
use Modules\Hr\Support\Recruitment\Mail\RecruitmentRejectionMail;
use Modules\Hr\Support\Recruitment\Mail\RecruitmentResponseReceiptMail;

/**
 * A campaign for "Field Officer", built in memory: the mails only read it.
 */
function recruitmentMailCampaign(): HiringCampaign
{
    $position = (new Position)->forceFill(['title_en' => 'Field Officer', 'title_ar' => 'موظف ميداني']);
    $vacancy = (new Vacancy)->setRelation('position', $position);

    return (new HiringCampaign)->forceFill(['ends_at' => now()->addWeek()])->setRelation('vacancy', $vacancy);
}

function recruitmentMailApplication(): RecruitmentApplication
{
    return (new RecruitmentApplication)
        ->forceFill(['submitted_at' => now(), 'consent_payload_json' => ['locale' => 'en']])
        ->setRelation('applicant', (new RecruitmentApplicant)->forceFill(['full_name' => 'Rami Haddad']))
        ->setRelation('campaign', recruitmentMailCampaign());
}

test('the campaign invite renders in both languages with the apply link', function () {
    $invite = (new RecruitmentCampaignInvite)
        ->forceFill(['full_name' => 'Rami Haddad', 'email_normalized' => 'rami@example.test'])
        ->setRelation('campaign', recruitmentMailCampaign());

    $html = (new RecruitmentCampaignInviteMail($invite, 'https://hub.test/careers/apply'))->render();

    expect($html)->toContain('Rami Haddad', 'Field Officer', 'موظف ميداني', 'rami@example.test', 'https://hub.test/careers/apply');
});

test('the interview notice renders the time, the kind of interview and the join link', function () {
    $interview = (new RecruitmentInterview)->forceFill([
        'interview_type' => 'technical',
        'location_type' => 'online',
        'location_value' => 'Teams',
        'meeting_url' => 'https://meet.test/abc',
        'timezone' => 'Asia/Damascus',
        'scheduled_at' => '2026-12-20 09:00:00',
        'ends_at' => '2026-12-20 09:45:00',
    ])->setRelation('application', recruitmentMailApplication());
    $notice = (new RecruitmentInterviewNotice)
        ->forceFill(['kind' => RecruitmentInterviewNotice::KIND_SCHEDULED, 'scheduled_for' => '2026-12-20 09:00:00'])
        ->setRelation('interview', $interview);

    $html = (new RecruitmentInterviewMail($notice))->render();

    expect($html)->toContain('Rami Haddad', 'Field Officer', 'Technical interview', '45 minutes', 'https://meet.test/abc');
});

test('the rejection renders the name and position in both languages', function () {
    $html = (new RecruitmentRejectionMail(recruitmentMailApplication()))->render();

    expect($html)->toContain('Rami Haddad', 'Field Officer', 'موظف ميداني');
});

test('the response receipt renders the candidate\'s own answers', function () {
    $application = recruitmentMailApplication()
        ->setRelation('formVersion', (new ApplicationFormVersion)->forceFill(['fields_json' => [
            ['key' => 'custom_motivation', 'type' => 'textarea', 'label' => ['en' => 'Why this role?', 'ar' => 'لماذا هذا الدور؟']],
        ]]))
        ->setRelation('answers', new Collection([
            (new RecruitmentApplicationAnswer)->forceFill(['field_key' => 'custom_motivation', 'answer_json' => ['value' => 'I know the area well.']]),
        ]))
        ->setRelation('files', new Collection);

    $html = (new RecruitmentResponseReceiptMail($application))->render();

    expect($html)->toContain('Rami Haddad', 'Field Officer', 'Why this role?', 'I know the area well.');
});
