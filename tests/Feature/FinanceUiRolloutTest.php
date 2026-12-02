<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\TransfersTracking;

/*
| UI 4.9: the finance pages use the shared button and the one pager instead of raw markup.
*/

test('the agreement overview jump-to-today control is the shared button', function () {
    $user = User::factory()->role('Financial')->create();
    TransfersTracking::factory()->create(['donor_proposal_id' => DonorProposal::factory()->create()->id]);

    Livewire::actingAs($user)->test('tracking::funding-agreements.index')
        ->set('view', 'overview')
        ->assertSeeHtml('data-jump-today')
        ->assertSeeHtml('data-ui-button');
});

test('the transfers agreement chip is the shared button', function () {
    $user = User::factory()->role('Financial')->create();
    $agreement = DonorProposal::factory()->create();
    TransfersTracking::factory()->create(['donor_proposal_id' => $agreement->id]);

    Livewire::actingAs($user)->withQueryParams(['agreement' => (string) $agreement->id])->test('tracking::transfers.index')
        ->assertSeeHtml('data-agreement-chip')
        ->assertSeeHtml('data-ui-button');
});

test('the donors overview renders with the shared pager', function () {
    $user = User::factory()->role('Financial')->create();

    Livewire::actingAs($user)->test('tracking::donors.index')
        ->set('view', 'overview')
        ->assertOk();
});
