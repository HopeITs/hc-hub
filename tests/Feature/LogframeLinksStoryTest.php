<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Tracking\Enums\ResultType;
use Modules\Tracking\Enums\ReviewStage;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalReviewer;
use Modules\Tracking\Models\Result;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->user = User::factory()->role('MEAL')->create();
    $this->program = Program::factory()->create();
    $this->proposal = Proposal::factory()->create();
    $this->project = placeRowFrom(['program_id' => $this->program->id, 'target_beneficiaries' => 10], proposal: $this->proposal);
});

test('the empty targets checklist switches the proposal to the logframe tab in place', function () {
    Livewire::actingAs($this->user)->test('tracking::proposals.show', ['proposal' => $this->proposal, 'embedded' => true])
        ->set('tab', 'targets')
        ->assertSeeHtml('data-test="open-logframe-tab"')
        ->assertDontSeeHtml('tab=logframe')
        ->set('tab', 'logframe')
        ->assertSet('tab', 'logframe');
})->skip('Removed with the project page (spec 2026-12-09): the embedded proposal view is gone');

test('the results framework never sends a proposal card to the project page, and leaves out a proposal the user cannot open', function () {
    Result::factory()->create(['type' => ResultType::Impact, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);

    Livewire::actingAs($this->user)->test('tracking::results.index')
        ->assertDontSeeHtml('data-test="proposal-logframe-card-'.$this->proposal->id.'"')
        ->assertDontSeeHtml('#proposal"')
        ->assertDontSeeHtml('data-test="proposal-logframes"');
});

test('the results framework links a proposal card to the proposal page for its reviewer', function () {
    $employeeId = insertHrEmployee(firstNameEn: 'Rana', lastNameEn: 'Reviewer');
    $reviewer = userWithRole('MEAL', $employeeId);
    ProposalReviewer::factory()->create(['proposal_id' => $this->proposal->id, 'stage' => ReviewStage::ConceptNote, 'employee_id' => $employeeId]);
    Result::factory()->create(['type' => ResultType::Impact, 'program_id' => $this->program->id, 'proposal_id' => $this->proposal->id]);

    Livewire::actingAs($reviewer)->test('tracking::results.index')
        ->assertSeeHtml('href="'.e(route('proposals.show', ['proposal' => $this->proposal, 'ptab' => 'logframe'])).'"')
        ->assertDontSeeHtml('#proposal"');
});
