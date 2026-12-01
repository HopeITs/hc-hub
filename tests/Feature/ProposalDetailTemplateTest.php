<?php

use Livewire\Livewire;
use Modules\Tracking\Enums\ProposalStatus;
use Modules\Tracking\Models\Proposal;

/**
 * The proposal page follows the detail template (UI 4.1): a head with at most one primary and two
 * secondary buttons, every other action in the shared More menu, and the dialogs grouped into partials.
 */
beforeEach(function () {
    $this->travelTo('2026-11-18');
    $this->user = userWithRole('Public Relations Manager');
    $this->proposal = Proposal::factory()->create(['status' => ProposalStatus::Submitted]);
});

/**
 * The HTML between two markers: the buttons a head shows before its More menu.
 */
function htmlBetween(string $html, string $from, string $to): string
{
    $start = strpos($html, $from);
    expect($start)->not->toBeFalse();

    $end = strpos($html, $to, $start);
    expect($end)->not->toBeFalse();

    return substr($html, $start, $end - $start);
}

/**
 * The opening tag of the button that carries the given data-test hook.
 */
function buttonTag(string $html, string $hook): string
{
    expect(preg_match('/<button\b[^>]*data-test="'.preg_quote($hook, '/').'"[^>]*>/', $html, $match))->toBe(1);

    return $match[0];
}

test('the page head shows one primary button and puts every other action in the More menu', function () {
    $html = Livewire::actingAs($this->user)->test('tracking::proposals.show', ['proposal' => $this->proposal])->html();

    $beforeMenu = htmlBetween($html, 'data-test="proposal-head"', 'data-action-menu');

    expect(substr_count($beforeMenu, '<button'))->toBe(1)
        ->and(substr_count($beforeMenu, 'data-tone="primary"'))->toBe(1)
        ->and($beforeMenu)->toContain('data-test="open-approve-modal"')
        ->and(substr($html, strpos($html, 'data-action-menu')))->toContain('data-test="open-hold-modal"', 'data-test="open-details-modal"');
});

test('the embedded head shows at most one primary and two secondary buttons, the rest under More', function (bool $compact, int $secondaryButtons) {
    $html = Livewire::actingAs($this->user)
        ->test('tracking::proposals.show', ['proposal' => $this->proposal, 'embedded' => true, 'compact' => $compact])
        ->html();

    $beforeMenu = htmlBetween($html, 'data-proposal-actions', 'data-action-menu');

    expect(substr_count($beforeMenu, '<button'))->toBe($secondaryButtons + 1)
        ->and(substr_count($beforeMenu, 'data-tone="primary"'))->toBe(1)
        ->and($html)->toContain('data-test="proposal-actions-more"')
        ->and(collect(['open-details-modal', 'open-status-modal', 'add-negotiation-note', 'open-hold-modal'])
            ->every(fn (string $hook): bool => str_contains($html, 'data-test="'.$hook.'"')))->toBeTrue();
})->with([
    'full head' => [false, 2],
    'compact head beside "Open proposal page"' => [true, 1],
]);

test('Open all and Close all over the folded sections use the shared button', function () {
    $html = Livewire::actingAs($this->user)->test('tracking::proposals.show', ['proposal' => $this->proposal])->html();

    expect(buttonTag($html, 'sections-open-all'))->toContain('data-ui-button')
        ->and(buttonTag($html, 'sections-close-all'))->toContain('data-ui-button');
});

test('the grouped dialog partials still render with the page', function () {
    Livewire::actingAs($this->user)
        ->test('tracking::proposals.show', ['proposal' => $this->proposal])
        ->assertSeeHtml('data-test="hold-modal"')
        ->assertSeeHtml('data-test="negotiation-modal"')
        ->assertSeeHtml('data-test="extension-modal"')
        ->call('openHoldModal')
        ->assertSet('showHoldModal', true)
        ->assertSeeHtml('data-test="hold-reason"');
});
