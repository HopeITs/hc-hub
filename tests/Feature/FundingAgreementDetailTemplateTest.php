<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorProposal;

/*
| The funding agreement detail page: detail-header (breadcrumb, status chip,
| actions + More) → summary → what needs attention → installments → transfers,
| built from the shared components. Donor reports live in the Report Tracker and
| the activity on the timeline pages, not here (hc_tracking 47d034bb).
*/

test('the agreement shows its summary, installments and transfers on one page', function () {
    $user = User::factory()->role('Financial')->create();
    $agreement = DonorProposal::factory()->create();

    Livewire::actingAs($user)
        ->test('tracking::funding-agreements.show', ['donorProposal' => $agreement])
        ->assertSeeHtml('data-agreement-summary')
        ->assertSeeHtml('data-installments')
        ->assertSeeHtml('data-transfers')
        ->assertDontSeeHtml('data-record-activity')
        ->assertDontSeeHtml('data-relation-tabs');
});

test('the agreement detail source has no arbitrary text sizes', function (string $file) {
    $source = file_get_contents(base_path('modules/Tracking/resources/views/pages/funding-agreements/'.$file));

    expect($source)->not->toMatch('/text-\[[^\]]+\]/');
})->with(['⚡show.blade.php', '_show-summary.blade.php', '_show-attention.blade.php', '_show-installments.blade.php', '_show-transfers.blade.php']);

// The installments and transfers tables override the shared data table's cell defaults with `!`; the rest of the page needs none.
test('the agreement detail header, summary and attention list have no important overrides', function (string $file) {
    $source = file_get_contents(base_path('modules/Tracking/resources/views/pages/funding-agreements/'.$file));

    expect($source)->not->toMatch('/(?<=[\s"\'`])[a-z][\w:\[\]\.\/%#-]*-[\w:\[\]\.\/%#-]*!(?=[\s"\'`>])/');
})->with(['⚡show.blade.php', '_show-summary.blade.php', '_show-attention.blade.php']);
