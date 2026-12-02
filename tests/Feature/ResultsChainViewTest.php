<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Tracking\Enums\ActivityStatus;
use Modules\Tracking\Enums\ResultType;
use Modules\Tracking\Models\ActivitySchedule;
use Modules\Tracking\Models\AnnualPlan;
use Modules\Tracking\Models\Indicator;
use Modules\Tracking\Models\LibraryIndicator;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\PlanIndicator;
use Modules\Tracking\Models\Project;
use Modules\Tracking\Models\ProjectActivityStatus;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Report;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Support\ResultsChain;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->viewer = User::factory()->role('Public Relations Manager')->create();

    $this->program = Program::factory()->create();
    $this->plan = AnnualPlan::factory()->create(['program_id' => $this->program->id, 'year' => 2026]);
    $this->proposal = Proposal::factory()->create(['name' => 'Water Access Proposal', 'requested_budget' => 987654.32]);

    $cityId = insertHrCity('Idlib', 'إدلب');
    $this->centerA = Project::factory()->create([
        'program_id' => $this->program->id,
        'center_id' => insertHrCenter($cityId, 'Hope Center Sarmada', 'مركز الأمل سرمدا'),
        'city_id' => $cityId,
    ]);
    $this->centerB = Project::factory()->create(['program_id' => $this->program->id, 'name' => 'Unmapped Water Project']);
    DB::table('project_proposal')->insert([
        ['project_id' => $this->centerA->id, 'proposal_id' => $this->proposal->id, 'target_beneficiaries' => 180],
        ['project_id' => $this->centerB->id, 'proposal_id' => $this->proposal->id, 'target_beneficiaries' => 90],
    ]);
});

function chainNode(?Proposal $proposal, ResultType $type, ?Result $parent = null, ?int $programId = null, ?string $statement = null): Result
{
    return Result::factory()->type($type)->create([
        'proposal_id' => $proposal?->id,
        'program_id' => $parent?->program_id ?? $programId,
        'parent_id' => $parent?->id,
        'statement' => $statement ?? fake()->unique()->sentence(),
    ]);
}

function chainIndicator(Result $result, ?string $name = null): Indicator
{
    $name ??= fake()->unique()->words(3, true);
    $entry = LibraryIndicator::factory()->create(['program_id' => null, 'name_ar' => $name, 'name_en' => $name]);

    return Indicator::factory()->create([
        'result_id' => $result->id,
        'library_indicator_id' => $entry->id,
        'code' => $entry->code,
        'name' => $entry->name_ar,
        'measure' => 'numeric',
    ]);
}

function chainTarget(Indicator $indicator, $source, ?Project $project, float $target): PlanIndicator
{
    // Y-16 (D-93): a proposal's target is committed at a place; an annual
    // plan's carries none (D-44). Stated here rather than left to the
    // factory, so every target of a run is shaped the same way.
    $fromPlan = $source instanceof AnnualPlan;

    return PlanIndicator::factory()->create([
        'source_type' => $fromPlan ? 'annual_plan' : 'proposal',
        'source_id' => $source->id,
        'indicator_id' => $indicator->id,
        'project_id' => $project?->id,
        'proposal_location_id' => $fromPlan || $project === null ? null : rowFor($project)->id,
        'target' => $target,
    ]);
}

function chainTab(User $user, Proposal $proposal): Testable
{
    return Livewire::actingAs($user)->test('tracking::annual-plans.show', ['annualPlan' => test()->plan]);
}

/**
 * Impact → outcome → output → activity of the proposal, an indicator with
 * one target per center, and a cross-cutting root.
 *
 * @return array<string, mixed>
 */
function chainProposalFramework(Proposal $proposal, Project $centerA, Project $centerB): array
{
    $programId = test()->program->id;
    $impact = chainNode(null, ResultType::Impact, programId: $programId, statement: 'Families live in safety.');
    $outcome = chainNode(null, ResultType::Outcome, $impact, statement: 'Water is reliably available.');
    $output = chainNode(null, ResultType::Output, $outcome, statement: 'Wells are rehabilitated.');
    $activity = chainNode(null, ResultType::Activity, $output, statement: 'Rehabilitate the village wells.');
    $crossCutting = chainNode(null, ResultType::CrossCutting, programId: $programId, statement: 'Gender is mainstreamed.');

    $indicator = chainIndicator($output, 'Wells rehabilitated');
    $targetA = chainTarget($indicator, test()->plan, $centerA, 100);
    $targetB = chainTarget($indicator, test()->plan, $centerB, 50);

    return compact('impact', 'outcome', 'output', 'activity', 'crossCutting', 'indicator', 'targetA', 'targetB');
}

test('the chain view renders every level, each indicator with its code and the per-center targets', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);

    chainTab($this->viewer, $this->proposal)
        ->assertSeeHtml('data-chain-view')
        ->assertSeeInOrder([
            'Families live in safety.',
            'Water is reliably available.',
            'Wells are rehabilitated.',
            'Rehabilitate the village wells.',
            __('results_framework.cross_cutting_group'),
            'Gender is mainstreamed.',
        ])
        ->assertSeeHtml('data-result-type="activity"')
        ->assertSeeHtml('data-tree-depth="3"')
        ->assertSee('Wells rehabilitated')
        ->assertSee($chain['indicator']->code)
        ->assertSee('Hope Center Sarmada')
        ->assertSee('Unmapped Water Project');
});

test('achievement counts approved reports only, per target', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    Report::factory()->approved()->create(['plan_indicator_id' => $chain['targetA']->id, 'value' => 40]);
    Report::factory()->create(['plan_indicator_id' => $chain['targetA']->id, 'value' => 50]);

    chainTab($this->viewer, $this->proposal)
        ->assertSeeHtml('data-chain-target="'.$chain['targetA']->id.'" data-percent="40"')
        ->assertSeeHtml('data-chain-target="'.$chain['targetB']->id.'" data-percent="0"')
        ->assertDontSeeHtml('data-percent="90"')
        ->assertDontSeeHtml('data-percent="60"');
});

test('the gap markers flag what is missing in the chain', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    $bareIndicator = chainIndicator($chain['outcome'], 'Households served');

    $html = chainTab($this->viewer, $this->proposal)->html();

    expect($html)
        ->toContain('data-chain-gap="no_indicators"')
        ->toContain('data-chain-gap="no_target"')
        ->toContain(__('results_framework.chain_gap_no_indicators'))
        ->toContain(__('results_framework.chain_gap_no_target'))
        ->and(substr_count($html, 'data-chain-gap="no_target"'))->toBe(1);
});

test('an indicator filter narrows the chain and promotes a node with its hidden lineage', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    $other = chainIndicator($chain['impact'], 'Lives protected');

    chainTab($this->viewer, $this->proposal)
        ->set('chainIndicator', (string) $chain['indicator']->library_indicator_id)
        ->assertSee('Wells are rehabilitated.')
        ->assertSeeHtml('data-chain-lineage')
        ->assertSeeInOrder(['Families live in safety.', 'Water is reliably available.', 'Wells are rehabilitated.'])
        ->assertDontSeeHtml('data-chain-indicator="'.$other->id.'"')
        ->assertDontSee('Rehabilitate the village wells.')
        ->assertSeeHtml('data-tree-depth="0" data-result-type="output"');
});

test('a center filter keeps only that center\'s targets', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    // Y-16 (D-93): the filter holds a location row, and only a proposal's
    // target is committed at one, so the program page is where it applies.
    $targetA = chainTarget($chain['indicator'], $this->proposal, $this->centerA, 100);
    $targetB = chainTarget($chain['indicator'], $this->proposal, $this->centerB, 50);

    Livewire::actingAs($this->viewer)->test('tracking::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->set('chainCenter', (string) rowFor($this->centerB)->id)
        ->assertSeeHtml('data-chain-target="'.$targetB->id.'"')
        ->assertDontSeeHtml('data-chain-target="'.$targetA->id.'"');
});

test('a saved link with a project id opens on the location row that took the project over', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    chainTarget($chain['indicator'], $this->proposal, $this->centerA, 100);
    $targetB = chainTarget($chain['indicator'], $this->proposal, $this->centerB, 50);
    $rowB = rowFor($this->centerB);

    // A project id that is not also a row id, so the translation is what answers.
    $legacy = Project::factory()->create(['id' => (int) ProposalLocation::query()->max('id') + 1000, 'program_id' => $this->program->id]);
    ProposalLocation::query()->whereKey($rowB->id)->update(['project_id' => $legacy->id]);

    expect(ProposalLocation::query()->whereKey($legacy->id)->exists())->toBeFalse();

    Livewire::withQueryParams(['chain_center' => (string) $legacy->id])
        ->actingAs($this->viewer)
        ->test('tracking::programs.show', ['program' => $this->program])
        ->assertSet('chainCenter', (string) $rowB->id);
});

test('an unknown filter value falls back to all', function (string $property) {
    chainProposalFramework($this->proposal, $this->centerA, $this->centerB);

    chainTab($this->viewer, $this->proposal)
        ->set($property, '999999')
        ->assertSee('Families live in safety.')
        ->assertSee('Rehabilitate the village wells.')
        ->assertSee('Gender is mainstreamed.');
})->with(['chainIndicator', 'chainCenter', 'chainDonor']);

test('the chain reads a flat number of queries for 3 or 30 nodes', function (string $page) {
    $plan = $this->plan;
    $programImpact = chainNode(null, ResultType::Impact, programId: $this->program->id);
    $proposalImpact = chainNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $proposalImpact->forceFill(['contributes_to_result_id' => $programImpact->id])->saveQuietly();

    $report = MonthlyReport::factory()->validated()->create(['project_id' => $this->centerA->id]);
    // Every status sits on one location row (Y-15), so seeding adds activities, not proposals.
    $row = ProposalLocation::factory()->forProject($this->centerA)->create(['proposal_id' => $this->proposal->id]);
    $seed = function (int $branches) use ($plan, $programImpact, $proposalImpact, $report, $row): void {
        foreach (range(1, $branches) as $index) {
            foreach ([[$this->proposal, $proposalImpact, $this->proposal], [null, $programImpact, $plan]] as [$proposal, $root, $source]) {
                $outcome = chainNode($proposal, ResultType::Outcome, $root);
                $activity = chainNode($proposal, ResultType::Activity, chainNode($proposal, ResultType::Output, $outcome));
                $target = chainTarget(chainIndicator($outcome), $source, $this->centerA, 10);
                Report::factory()->approved()->create(['plan_indicator_id' => $target->id, 'value' => 4]);
                ProjectActivityStatus::factory()->forLocation($row)->create(['result_id' => $activity->id, 'monthly_report_id' => $report->id]);
                ActivitySchedule::factory()->create(['result_id' => $activity->id, 'month' => '2026-03-01']);
            }
        }
    };

    $render = fn (): Testable => match ($page) {
        'program' => Livewire::actingAs($this->viewer)->test('tracking::programs.show', ['program' => $this->program])->set('tab', 'results'),
        'annual plan' => Livewire::actingAs($this->viewer)->test('tracking::annual-plans.show', ['annualPlan' => $plan]),
    };

    $countQueries = function () use ($render): array {
        $render();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $render();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $queries;
    };

    $seed(1);
    $small = $countQueries();
    $seed(9);
    $large = $countQueries();

    expect(count($large))->toBe(count($small))
        ->and(collect($large)->filter(fn (string $sql): bool => str_contains($sql, 'amount') || str_contains($sql, 'budget'))->all())->toBe([]);
})->with(['program', 'annual plan']);

test('proposal and donor names render as text without links for a user without proposals.view', function () {
    $programImpact = chainNode(null, ResultType::Impact, programId: $this->program->id, statement: 'Program impact.');
    $proposalImpact = chainNode($this->proposal, ResultType::Impact, programId: $this->program->id);
    $proposalImpact->forceFill(['contributes_to_result_id' => $programImpact->id])->saveQuietly();
    $donorName = $this->proposal->donor->name;
    // A MEAL officer: the MEAL Manager slot holder is granted proposals.view (meal_manager_grants).
    $meal = User::factory()->role('MEAL')->create();

    Livewire::actingAs($meal)->test('tracking::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->assertSee('Water Access Proposal')
        ->assertSee($donorName)
        ->assertDontSeeHtml(route('proposals.show', $this->proposal))
        ->assertDontSeeHtml(route('donors.show', $this->proposal->donor))
        ->assertDontSee('987,654')
        ->assertDontSee('987654');

    Livewire::actingAs($this->viewer)->test('tracking::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->assertSeeHtml(route('proposals.show', $this->proposal))
        ->assertSeeHtml(route('donors.show', $this->proposal->donor));
});

test('the chain renders in Arabic with logical classes and keeps the tree order', function () {
    app()->setLocale('ar');
    chainProposalFramework($this->proposal, $this->centerA, $this->centerB);

    $html = chainTab($this->viewer, $this->proposal)
        ->assertSee(__('results_framework.chain_heading'))
        ->assertSee('مركز الأمل سرمدا')
        ->assertSeeInOrder(['Families live in safety.', 'Water is reliably available.', 'Wells are rehabilitated.', 'Rehabilitate the village wells.'])
        ->html();

    $chainHtml = substr($html, strpos($html, 'data-chain-view'));

    expect($chainHtml)->not->toMatch('/class="[^"]*\b(ml|mr|pl|pr|left|right)-\d/');
});

test('an empty framework offers Start Logical Framework only to results.create holders', function () {
    chainTab(mealManager(), $this->proposal)
        ->assertSee(__('results_framework.chain_start'));

    chainTab($this->viewer, $this->proposal)
        ->assertSee(__('results_framework.chain_empty_heading'))
        ->assertDontSee(__('results_framework.chain_start'));
});

test('an activity shows its planned months and the center calendar under a center filter', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    ActivitySchedule::factory()->create(['result_id' => $chain['activity']->id, 'month' => '2026-03-01']);
    ActivitySchedule::factory()->create(['result_id' => $chain['activity']->id, 'month' => '2026-04-01', 'weeks' => [1, 2]]);
    $activityIndicator = chainIndicator($chain['activity']);
    chainTarget($activityIndicator, $this->plan, $this->centerA, 10);
    chainTarget($activityIndicator, $this->plan, $this->centerB, 10);

    // The annual plan reads the program framework, which has no location rows: the program calendar stays under a center filter.
    chainTab($this->viewer, $this->proposal)
        ->assertSeeHtml('data-chain-schedule-month="2026-03"')
        ->assertSeeHtml('data-chain-schedule-month="2026-04"')
        ->assertSee(trans_choice('results_framework.chain_weeks', 2, ['weeks' => '1, 2']))
        ->set('chainCenter', (string) $this->centerA->id)
        ->assertSeeHtml('data-chain-schedule-month="2026-03"');
});

test('a proposal activity takes the calendar of the location row carrying the filtered center, else the proposal calendar', function () {
    $impact = chainNode($this->proposal, ResultType::Impact, statement: 'Families live in safety.');
    $outcome = chainNode($this->proposal, ResultType::Outcome, $impact);
    $output = chainNode($this->proposal, ResultType::Output, $outcome);
    $activity = chainNode($this->proposal, ResultType::Activity, $output, statement: 'Rehabilitate the village wells.');
    ActivitySchedule::factory()->create(['result_id' => $activity->id, 'month' => '2026-03-01']);
    $centerRow = ProposalLocation::factory()->forProject($this->centerB)->create(['proposal_id' => $this->proposal->id]);
    ActivitySchedule::factory()->forLocation($centerRow)->create(['result_id' => $activity->id, 'month' => '2026-06-01']);
    $indicator = chainIndicator($activity);
    chainTarget($indicator, $this->proposal, $this->centerA, 10);
    chainTarget($indicator, $this->proposal, $this->centerB, 10);

    $monthsUnder = function (string $center) use ($activity): array {
        $tree = ResultsChain::forProposal($this->proposal, ['indicator' => '', 'center' => $center, 'donor' => ''])['tree'];
        $find = function (array $nodes) use (&$find, $activity): ?array {
            foreach ($nodes as $candidate) {
                if ($candidate['result']->id === $activity->id) {
                    return $candidate;
                }

                if (($found = $find($candidate['children'])) !== null) {
                    return $found;
                }
            }

            return null;
        };

        return array_keys($find($tree)['schedule']);
    };

    // Y-16 (D-93): the center filter holds a location row id.
    expect($monthsUnder(''))->toBe(['2026-03'])
        ->and($monthsUnder((string) $centerRow->id))->toBe(['2026-06'])
        ->and($monthsUnder((string) rowFor($this->centerA)->id))->toBe(['2026-03']);
});

test('an activity shows each center\'s confirmed status as a text badge, only the selected center under a filter', function () {
    $chain = chainProposalFramework($this->proposal, $this->centerA, $this->centerB);
    // Y-16 (D-93): a confirmed status sits on a location row and is named by its place.
    $rowA = rowFor($this->centerA);
    $rowB = rowFor($this->centerB);
    ProjectActivityStatus::factory()->forLocation($rowA)->create(['result_id' => $chain['activity']->id, 'status' => ActivityStatus::Started]);
    ProjectActivityStatus::factory()->forLocation($rowB)->create(['result_id' => $chain['activity']->id, 'status' => ActivityStatus::Completed]);
    chainTarget(chainIndicator($chain['activity']), $this->proposal, $this->centerA, 10); // the center filter keeps an activity with a target in that center

    Livewire::actingAs($this->viewer)->test('tracking::programs.show', ['program' => $this->program])->set('tab', 'results')
        ->assertSeeHtml('data-chain-activity-status="'.$rowA->id.'"')
        ->assertSeeHtml('data-chain-activity-status="'.$rowB->id.'"')
        ->assertSeeInOrder(['Hope Center Sarmada', ActivityStatus::Started->label(), ActivityStatus::Completed->label()])
        ->set('chainCenter', (string) $rowA->id)
        ->assertSeeHtml('data-chain-activity-status="'.$rowA->id.'"')
        ->assertDontSeeHtml('data-chain-activity-status="'.$rowB->id.'"');
});

test('an activity without a confirmed status shows no status badge', function () {
    chainProposalFramework($this->proposal, $this->centerA, $this->centerB);

    chainTab($this->viewer, $this->proposal)->assertDontSeeHtml('data-chain-activity-status=');
});
