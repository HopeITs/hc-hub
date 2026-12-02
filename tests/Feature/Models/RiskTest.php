<?php

use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Risk;

test('a register risk belongs to the location row that owns it', function () {
    $row = placeRow();
    $risk = Risk::factory()->onRow($row)->create();

    expect($risk->location)->toBeInstanceOf(ProposalLocation::class)
        ->and($risk->location->id)->toBe($row->id)
        ->and($risk->proposal_id)->toBe($row->proposal_id);
});

test('a risk casts happened to a boolean', function () {
    expect(Risk::factory()->create()->fresh()->happened)->toBeFalse()
        ->and(Risk::factory()->happened()->create()->fresh()->happened)->toBeTrue();
});
