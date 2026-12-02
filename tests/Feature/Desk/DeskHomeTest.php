<?php

use Livewire\Livewire;
use Modules\Core\Models\User;

test('a first visit greets the viewer once, on the account: Got it hides the welcome in every later visit', function () {
    $user = User::factory()->role('Team Member')->create();

    Livewire::actingAs($user)->test('pages::desk.index')
        ->assertSeeHtml('data-desk-welcome')
        ->assertSee(__('desk.welcome.title'))
        ->call('dismissWelcome')
        ->assertDontSeeHtml('data-desk-welcome');

    expect($user->fresh()->page_prefs)->toMatchArray(['desk.welcomed' => true])
        ->and($user->fresh()->desk_layout)->toBeNull();

    Livewire::actingAs($user->fresh())->test('pages::desk.index')->assertDontSeeHtml('data-desk-welcome');
});

test('someone who has arranged their Desk is never welcomed, even after going back to the role layout', function () {
    $user = User::factory()->role('Team Member')->create();

    Livewire::actingAs($user)->test('pages::desk.index')
        ->call('removePanel', 'coming')
        ->assertDontSeeHtml('data-desk-welcome')
        ->call('resetLayout')
        ->assertDontSeeHtml('data-desk-welcome');

    expect($user->fresh()->desk_layout)->toBeNull();
});

test('dismissing the welcome keeps the other page preferences', function () {
    $user = User::factory()->role('Team Member')->create(['page_prefs' => ['proposal.sections' => ['logframe']]]);

    Livewire::actingAs($user)->test('pages::desk.index')->call('dismissWelcome');

    expect($user->fresh()->page_prefs)->toEqual(['proposal.sections' => ['logframe'], 'desk.welcomed' => true]);
});

test('an empty Desk says so and offers the ready layouts; a Desk with cards does not', function () {
    $empty = User::factory()->role('Team Member')->create(['desk_layout' => []]);

    Livewire::actingAs($empty)->test('pages::desk.index')
        ->assertSeeHtml('data-desk-empty')
        ->assertSee(__('desk.empty_desk.title'))
        ->assertSeeHtml('data-desk-add');

    Livewire::actingAs(User::factory()->role('Team Member')->create())->test('pages::desk.index')
        ->assertDontSeeHtml('data-desk-empty');
});

test('the Desk has one Undo toast for removals, ready layouts and placed items', function () {
    $html = Livewire::actingAs(User::factory()->role('Team Member')->create())->test('pages::desk.index')->html();

    expect(substr_count($html, 'class="dk-undo"'))->toBe(1)
        ->and($html)->toContain('x-data="deskUndo(')
        ->toContain("offer('removed'")
        ->toContain("offer('applied'")
        ->toContain("offer('placed'")
        ->not->toContain('data-desk-layout-applied')
        ->not->toContain('data-desk-item-placed');
});
