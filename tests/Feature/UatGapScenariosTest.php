<?php

use App\Models\Activity;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaRequestFiles;
use Modules\MediaRequests\Support\MediaTeam;
use Modules\Tracking\Actions\Donors\ApproveDonor;
use Modules\Tracking\Actions\MonthlyReports\DecideMonthlyReportReopen;
use Modules\Tracking\Actions\MonthlyReports\RequestMonthlyReportReopen;
use Modules\Tracking\Actions\Proposals\ApproveProposal;
use Modules\Tracking\Actions\Proposals\SaveProposal;
use Modules\Tracking\Actions\Proposals\TransitionProposal;
use Modules\Tracking\Enums\ArStatus;
use Modules\Tracking\Enums\Currency;
use Modules\Tracking\Enums\DonorApprovalStatus;
use Modules\Tracking\Enums\MonthlyReportStatus;
use Modules\Tracking\Enums\ProposalStatus;
use Modules\Tracking\Events\ProposalStatusChanged;
use Modules\Tracking\Models\Donor;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\LibraryIndicator;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\Project;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\TransfersTracking;
use Modules\Tracking\Support\DonorReportAggregator;

/*
| UAT gap scenarios (6.2): GM-01, GM-02, GM-03 / PM-10, FI-01, MG-05, ME-04,
| ME-06, PM-07, PR-02 and MR-19, each as the user story words it.
*/

beforeEach(fn () => $this->travelTo('2026-10-14 10:00:00'));

/**
 * A submitted proposal planned from 2026-11-01 to 2027-10-31.
 */
function uatSubmittedProposal(): Proposal
{
    return Proposal::factory()->create([
        'status' => ProposalStatus::Submitted,
        'planned_date_begin' => '2026-11-01',
        'planned_date_end' => '2027-10-31',
    ]);
}

/**
 * @return array<string, string>
 */
function uatApprovalInput(): array
{
    return [
        'actual_date_begin' => '2026-11-01',
        'actual_date_end' => '2027-10-31',
        'decision_date' => '2026-10-13',
        'approval_note' => 'The donor confirmed the grant by email on 12 October.',
    ];
}

/**
 * Valid create data for SaveProposal with one complete place.
 *
 * @return array<string, mixed>
 */
function uatProposalData(int $donorId): array
{
    return [
        'name' => 'Winter Shelter Response',
        'internalProjectNumber' => 'HC-2026-962',
        'donorId' => $donorId,
        'locations' => [placePayload()],
        'beneficiaries' => [],
        'plannedDateBegin' => '2026-11-01',
        'plannedDateEnd' => '2027-10-31',
        'notes' => '',
        'startingStage' => 'concept note',
        'skipReason' => null,
    ];
}

test('GM-02: the General Manager is refused proposal approval and nothing is written', function () {
    $proposal = uatSubmittedProposal();
    $place = approvablePlace($proposal);
    $manager = userWithRole('General Manager');
    Event::fake([ProposalStatusChanged::class]);

    $this->actingAs($manager);

    expect(fn () => app(ApproveProposal::class)->handle($proposal, ProposalStatus::Submitted, uatApprovalInput()))
        ->toThrow(AuthorizationException::class);

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Submitted)
        ->and($proposal->statusNotes()->count())->toBe(0)
        ->and($place->fresh()->start_date)->toBeNull();

    Event::assertNotDispatched(ProposalStatusChanged::class);
});

test('GM-03 / PM-10: the PR Manager approval is refused for a place with no program and no center, and nothing is written', function () {
    $proposal = uatSubmittedProposal();
    $complete = approvablePlace($proposal);
    ProposalLocation::factory()->for($proposal)->create();
    Event::fake([ProposalStatusChanged::class]);

    $this->actingAs(userWithRole('Public Relations Manager'));

    try {
        app(ApproveProposal::class)->handle($proposal, ProposalStatus::Submitted, uatApprovalInput());
        $errors = null;
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors)->not->toBeNull()
        ->and($errors['locations_complete'])->toBe([__('proposals.locations_incomplete')])
        ->and($proposal->fresh()->status)->toBe(ProposalStatus::Submitted)
        ->and($proposal->statusNotes()->count())->toBe(0)
        ->and($complete->fresh()->start_date)->toBeNull();

    Event::assertNotDispatched(ProposalStatusChanged::class);
});

test('GM-01: after the General Manager approves a pending donor, the PR user saves the proposal with that donor', function () {
    $fundraiser = userWithRole('Public Relations');
    $manager = userWithRole('General Manager');
    $donor = Donor::factory()->pending($fundraiser)->create();

    $this->actingAs($fundraiser);
    expect(fn () => app(SaveProposal::class)->handle(null, uatProposalData($donor->id), $fundraiser))
        ->toThrow(ValidationException::class);
    expect(Proposal::query()->count())->toBe(0);

    $this->actingAs($manager);
    app(ApproveDonor::class)->handle($donor, $manager);
    expect($donor->fresh()->approval_status)->toBe(DonorApprovalStatus::Approved);

    $this->actingAs($fundraiser);
    $proposal = app(SaveProposal::class)->handle(null, uatProposalData($donor->id), $fundraiser);

    expect($proposal->donor_id)->toBe($donor->id)
        ->and(Proposal::query()->count())->toBe(1);
});

test('FI-01: Financial moves a proposal draft to review with a budget and is blocked without one', function () {
    $financial = userWithRole('Financial');
    $draft = fn (?string $budget): Proposal => tap(
        Proposal::factory()->create([
            'status' => ProposalStatus::ProposalDraft,
            'requested_budget' => $budget,
            'requested_currency' => $budget === null ? null : Currency::Usd,
        ]),
        fn (Proposal $proposal) => ProposalLocation::factory()->for($proposal)->complete()->create(['target_beneficiaries' => 400]),
    );

    $without = $draft(null);
    $this->actingAs($financial);

    try {
        app(TransitionProposal::class)->handle($without, ProposalStatus::ProposalReview, ProposalStatus::ProposalDraft, []);
        $errors = null;
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors['budget'] ?? null)->toBe([__('proposals.budget_required')])
        ->and($without->fresh()->status)->toBe(ProposalStatus::ProposalDraft);

    $with = $draft('120000.00');
    app(TransitionProposal::class)->handle($with, ProposalStatus::ProposalReview, ProposalStatus::ProposalDraft, []);

    expect($with->fresh()->status)->toBe(ProposalStatus::ProposalReview);
});

test('MG-05: the reopen decision shows on the Monthly Reports page and in the preparer\'s notifications', function () {
    $this->travelTo('2026-11-02 10:00:00');
    $city = insertHrCity('Aleppo');
    $ownerEmployee = insertHrEmployee(firstNameEn: 'Omar', lastNameEn: 'Owner');
    $owner = userWithRole('Public Relations', $ownerEmployee);
    $project = Activity::withoutRecording(fn () => Project::factory()->active()->create([
        'city_id' => $city, 'center_id' => null, 'user_id' => $ownerEmployee,
        'start_date' => '2026-10-01', 'end_date' => '2026-12-31',
    ]));
    $report = Activity::withoutRecording(fn () => MonthlyReport::factory()->validated()->create([
        'project_id' => $project->id, 'period' => '2026-10-01',
        'submitted_by' => $owner->id, 'prepared_by' => $owner->id,
    ]));
    $decider = mealManager();

    $this->actingAs($owner);
    $request = app(RequestMonthlyReportReopen::class)->handle($report->fresh(), MonthlyReportStatus::Validated, 'The October totals were mistyped.');

    $this->actingAs($decider);
    app(DecideMonthlyReportReopen::class)->handle($report->fresh(), $request->id, MonthlyReportStatus::Validated, false, 'The totals match the attendance sheets.');

    Livewire::actingAs($owner)->test('tracking::monthly-reports.show', ['monthlyReport' => $report->fresh()])
        ->assertSeeHtml('data-reopen-request')
        ->assertSeeText('The totals match the attendance sheets.');

    expect(UserNotification::query()->forUser($owner)->count())->toBeGreaterThan(0);
});

test('MG-05: the old My Reporting Duties address redirects to Donor Reports', function () {
    $this->actingAs(userWithRole('General Manager'))
        ->get('/reporting-duties')
        ->assertRedirect(route('donor-reports.index'));
});

test('ME-04: a donor report with nothing validated shows zero figures', function () {
    $proposal = donorReportProposal();
    $center = donorReportCenter($proposal);
    $library = LibraryIndicator::factory()->create();
    $target = donorReportTarget($proposal, $center, $library, '100');
    donorReportFigures($center, '2026-01', $library, [$target->id => ['value' => 40]], MonthlyReportStatus::Submitted);
    donorReportMonth($center, '2026-02', MonthlyReportStatus::Draft);

    $snapshot = app(DonorReportAggregator::class)->aggregate(
        $proposal->fresh(),
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-03-31'),
        false,
    );
    $row = collect($snapshot['indicators'])->firstWhere('indicator_id', $target->indicator_id);

    expect($snapshot['completeness']['has_validated_data'])->toBeFalse()
        ->and($row['period']['value'])->toEqual(0.0)
        ->and($row['cumulative']['value'])->toEqual(0.0)
        ->and($row['achievement'])->toEqual(0.0);
});

test('ME-06: MEAL is refused proposal approval and nothing is written', function () {
    $proposal = uatSubmittedProposal();
    $place = approvablePlace($proposal);
    Event::fake([ProposalStatusChanged::class]);

    $this->actingAs(userWithRole('MEAL'));

    expect(fn () => app(ApproveProposal::class)->handle($proposal, ProposalStatus::Submitted, uatApprovalInput()))
        ->toThrow(AuthorizationException::class);

    expect($proposal->fresh()->status)->toBe(ProposalStatus::Submitted)
        ->and($proposal->statusNotes()->count())->toBe(0)
        ->and($place->fresh()->start_date)->toBeNull();

    Event::assertNotDispatched(ProposalStatusChanged::class);
});

test('PM-07: the PR Manager is refused approving a donor and editing a transfer', function () {
    $prManager = userWithRole('Public Relations Manager');
    $donor = Donor::factory()->pending(userWithRole('Public Relations'))->create();

    $this->actingAs($prManager);
    expect(fn () => app(ApproveDonor::class)->handle($donor, $prManager))->toThrow(AuthorizationException::class)
        ->and($donor->fresh()->approval_status)->toBe(DonorApprovalStatus::Pending);

    $agreement = DonorProposal::factory()->create(['currency' => Currency::Usd]);
    $tranche = TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id, 'payment_amount' => '500.00']);
    $prManager->givePermissionTo('transfers.view');
    $fresh = fn () => Livewire::actingAs($prManager)->test('tracking::transfers.index');

    $fresh()->call('openTransferEdit', $tranche->id)->assertForbidden();
    $fresh()->set('transferAgreementId', (string) $agreement->id)
        ->set('paymentAmount', '900.00')
        ->set('transferredCurrency', Currency::Usd->value)
        ->set('transferArStatus', ArStatus::Pending->value)
        ->call('saveTransfer')->assertForbidden();

    expect($tranche->fresh()->payment_amount)->toBe('500.00');
});

test('PR-02: the donor picker on the proposal form lists approved donors only', function () {
    $fundraiser = userWithRole('Public Relations');
    $other = userWithRole('Public Relations');
    Donor::factory()->create(['name' => 'Approved Aid']);
    Donor::factory()->pending($other)->create(['name' => 'Someone Elses Request']);

    Livewire::actingAs($fundraiser)->test('tracking::proposals.index')->call('openCreateModal')
        ->assertSee('Approved Aid')
        ->assertDontSee('Someone Elses Request');
});

test('MR-19: a delivered jpg and png result is served in the showcase to a signed-in user, a non-image file is not', function () {
    Storage::fake('local');
    $requester = userWithRole('Team Member', insertHrEmployee());
    $member = userWithRole('Media Team', insertHrEmployee());
    $outsider = userWithRole('Team Member', insertHrEmployee());
    $request = Activity::withoutRecording(fn (): MediaRequest => MediaRequest::factory()->create([
        'requester_id' => $requester->employee_id,
        'program_id' => Program::factory()->create(['code' => '002', 'slug' => 'MP'])->id,
        'assignee_id' => $member->employee_id,
        'status' => MediaRequestStatus::InProgress,
    ]));
    app(MediaTeam::class)->flush();

    app(MediaRequestFiles::class)->attach($request, $member, 'result', [validUpload('design.jpg'), validUpload('design.png'), validUpload('design.pdf')]);
    Activity::withoutRecording(fn () => $request->update(['status' => MediaRequestStatus::Delivered, 'delivered_at' => now()]));

    $files = $request->filesIn('result')->get()->keyBy(fn ($media) => $media->type->value);

    $this->actingAs($outsider);
    $this->get(route('media-requests.files.showcase', $files['jpg']))->assertOk();
    $this->get(route('media-requests.files.showcase', $files['png']))->assertOk();
    $this->get(route('media-requests.files.showcase', $files['pdf']))->assertNotFound();
});
