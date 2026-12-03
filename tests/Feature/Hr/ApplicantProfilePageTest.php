<?php

use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\RecruitmentApplicant;

test('an HR administrator opens an applicant profile and its dialogs render', function () {
    $applicant = RecruitmentApplicant::query()->forceCreate([
        'full_name' => 'Sara Ahmad', 'email_normalized' => 'sara@example.com', 'phone_normalized' => '0912345678',
        'city_id' => City::factory()->create()->id, 'source' => 'public',
    ]);

    $this->actingAs(User::factory()->role('HR-SYR')->create())
        ->get(route('hr.recruitment.applicants.show', $applicant->id))
        ->assertOk()
        ->assertSee('Sara Ahmad');
});
