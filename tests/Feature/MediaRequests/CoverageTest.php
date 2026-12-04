<?php

use App\Models\Activity;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaRequestWorkflow;
use Modules\MediaRequests\Support\MediaTeam;

/*
| Coverage by governorate (M14-2): a shoot is done by the team of its place,
| the media manager may send someone from elsewhere, other work is open to all.
*/

const COVERAGE_SHOW = 'media-requests::requests.show';

beforeEach(function () {
    $this->cities = collect(['ALP', 'LAT', 'TAR', 'HMS', 'DMS', 'RQA'])
        ->mapWithKeys(fn (string $slug): array => [$slug => City::factory()->create(['slug' => $slug, 'name_en' => ['ALP' => 'Aleppo', 'LAT' => 'Latakia'][$slug] ?? $slug])]);
    $this->manager = userWithRole('General Manager', insertHrEmployee());
    $this->requester = userWithRole('Team Member', insertHrEmployee());
    $this->approver = userWithRole('Managers', insertHrEmployee());
    $this->program = Program::factory()->create(['manager_id' => $this->approver->employee_id]);
    app(MediaTeam::class)->flush();
});

function coverageMember(string $slug): User
{
    return userWithRole('Media Team', insertHrEmployee(test()->cities[$slug]->id, $slug));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function coverageRequest(string $slug, array $attributes = []): MediaRequest
{
    return Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => test()->requester->employee_id,
        'program_id' => test()->program->id,
        'service' => '002',
        'type' => 'shoot',
        'city_id' => test()->cities[$slug]->id,
        'status' => S::ToClaim,
        'status_changed_at' => now(),
        ...$attributes,
    ]));
}

test('a shoot is claimable only by the team of its governorate', function () {
    $aleppo = coverageMember('ALP');
    $latakia = coverageMember('LAT');
    $request = coverageRequest('ALP');
    app(MediaTeam::class)->flush();

    expect($aleppo->can('claim', $request))->toBeTrue()
        ->and($latakia->can('claim', $request))->toBeFalse();

    expect(fn () => app(MediaRequestWorkflow::class)->claim($request, $latakia))->toThrow(AuthorizationException::class);

    app(MediaRequestWorkflow::class)->claim($request, $aleppo);
    expect($request->fresh()->assignee_id)->toBe($aleppo->employee_id);
});

test('a served-by governorate falls to the covering team, nearest first', function () {
    $latakia = coverageMember('LAT');
    $tartus = coverageMember('TAR');
    $homs = coverageMember('HMS');
    $damascus = coverageMember('DMS');
    $tartusRequest = coverageRequest('TAR');
    $damascusRequest = coverageRequest('DMS');
    app(MediaTeam::class)->flush();

    expect($latakia->can('claim', $tartusRequest))->toBeTrue()
        ->and($tartus->can('claim', $tartusRequest))->toBeFalse()
        ->and($homs->can('claim', $damascusRequest))->toBeTrue()
        ->and($latakia->can('claim', $damascusRequest))->toBeTrue()
        ->and(app(MediaTeam::class)->areaTeams($damascusRequest))->toBe(['DMS', 'HMS', 'LAT'])
        ->and(app(MediaTeam::class)->membersFor(null, $damascusRequest)->pluck('id')->take(3)->all())
        ->toBe([$damascus->id, $homs->id, $latakia->id]);
});

test('a shoot with no governorate or a member with none is covered by nobody', function () {
    $noPlace = userWithRole('Media Team', insertHrEmployee());
    $aleppo = coverageMember('ALP');
    $request = coverageRequest('ALP', ['city_id' => null]);
    $other = coverageRequest('ALP');
    app(MediaTeam::class)->flush();

    expect($aleppo->can('claim', $request))->toBeFalse()
        ->and($noPlace->can('claim', $other))->toBeFalse();
});

test('work that is not a shoot is open to the whole team', function (string $service, string $type) {
    $latakia = coverageMember('LAT');
    $request = coverageRequest('ALP', ['service' => $service, 'type' => $type]);
    app(MediaTeam::class)->flush();

    expect(app(MediaTeam::class)->onSite($request))->toBeFalse()
        ->and($latakia->can('claim', $request))->toBeTrue();
})->with([
    'design' => ['001', 'new'],
    'video editing' => ['003', 'export'],
    'photo export' => ['002', 'export'],
]);

test('the media manager may send someone from another place, a member may not', function () {
    $aleppo = coverageMember('ALP');
    $latakia = coverageMember('LAT');
    $request = coverageRequest('ALP');
    app(MediaTeam::class)->flush();

    app(MediaRequestWorkflow::class)->assign($request, $this->manager, $latakia->employee_id);

    expect($request->fresh()->assignee_id)->toBe($latakia->employee_id)
        ->and($request->fresh()->status)->toBe(S::Assigned)
        ->and($aleppo->can('assign', $request))->toBeFalse();
});

test('the assign dialog offers the team of the place first and the others as an exception', function () {
    $latakia = coverageMember('LAT');
    $aleppo = coverageMember('ALP');
    $request = coverageRequest('ALP');
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(COVERAGE_SHOW, ['mediaRequest' => $request])
        ->assertSeeHtml('data-test="coverage-note"')
        ->call('act', 'assign')
        ->assertSeeInOrder([$aleppo->name, 'Aleppo', $latakia->name, 'Latakia', __('media_requests.coverage.other')]);
});

test('approving a shoot suggests the team of the place, and nobody when none covers it', function () {
    coverageMember('LAT');
    $aleppo = coverageMember('ALP');
    $covered = coverageRequest('ALP', ['status' => S::MediaApproval]);
    $uncovered = coverageRequest('HMS', ['status' => S::MediaApproval]);
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(COVERAGE_SHOW, ['mediaRequest' => $covered])
        ->call('act', 'approveMedia')
        ->assertSet('assigneeId', (string) $aleppo->employee_id);

    Livewire::actingAs($this->manager)->test(COVERAGE_SHOW, ['mediaRequest' => $uncovered])
        ->assertSeeHtml('data-test="coverage-none"')
        ->call('act', 'approveMedia')
        ->assertSet('assigneeId', '');
});

test('a governorate under a service agreement says so', function () {
    coverageMember('ALP');
    $request = coverageRequest('RQA');
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(COVERAGE_SHOW, ['mediaRequest' => $request])
        ->assertSeeHtml('data-test="coverage-agreement"');
});

test('a request that is not a shoot shows no coverage hint', function () {
    coverageMember('ALP');
    $request = coverageRequest('ALP', ['service' => '001', 'type' => 'new']);
    app(MediaTeam::class)->flush();

    Livewire::actingAs($this->manager)->test(COVERAGE_SHOW, ['mediaRequest' => $request])
        ->assertDontSeeHtml('data-test="coverage-note"')
        ->assertDontSeeHtml('data-test="coverage-none"');
});
