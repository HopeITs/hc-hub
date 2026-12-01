<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\DonorReport;

/*
| The funding agreement is the reference Detail page (UI plan task 3.2):
| detail-header (breadcrumb, status chip, at most 3 actions + More) → summary → relation-tabs → panels,
| built from the shared components only.
*/

test('the agreement opens on the tranches tab and shows one related list at a time', function () {
    $user = User::factory()->role('Financial')->create();
    $agreement = DonorProposal::factory()->create();
    DonorReport::factory()->create(['donor_proposal_id' => $agreement->id]);

    Livewire::actingAs($user)
        ->test('tracking::funding-agreements.show', ['donorProposal' => $agreement])
        ->assertSet('tab', 'tranches')
        ->assertSeeHtml('data-relation-tabs')
        ->assertSeeHtml('data-tab-panel="tranches"')
        ->assertSeeHtml('data-tranches')
        ->assertDontSeeHtml('data-donor-reports')
        ->set('tab', 'reports')
        ->assertSeeHtml('data-donor-reports')
        ->assertDontSeeHtml('data-tranches')
        ->set('tab', 'not-a-tab')
        ->assertSet('tab', 'tranches');
});

test('report rows keep edit and delete in a row menu', function () {
    $user = User::factory()->role('Financial')->create();
    $agreement = DonorProposal::factory()->create();
    $report = DonorReport::factory()->create(['donor_proposal_id' => $agreement->id]);

    Livewire::actingAs($user)
        ->test('tracking::funding-agreements.show', ['donorProposal' => $agreement])
        ->set('tab', 'reports')
        ->assertSeeHtml('data-test="report-menu-'.$report->id.'"')
        ->assertSeeHtml('data-action-menu');
});

test('the agreement detail source has no raw controls, arbitrary text sizes or important overrides', function (string $file) {
    $source = file_get_contents(base_path('modules/Tracking/resources/views/pages/funding-agreements/'.$file));

    expect($source)->not->toMatch('/<(button|input)\b/i')
        ->and($source)->not->toMatch('/text-\[[^\]]+\]/')
        ->and($source)->not->toMatch('/(?<=[\s"\'`])[a-z][\w:\[\]\.\/%#-]*-[\w:\[\]\.\/%#-]*!(?=[\s"\'`>])/');
})->with(['⚡show.blade.php', '_show-tranches.blade.php', '_show-reports.blade.php', '_show-overview.blade.php', '_show-attention.blade.php', '_show-connections.blade.php']);
