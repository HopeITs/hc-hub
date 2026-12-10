<?php

/**
 * A card popped out of the home screen: dashboard/window/{tile} draws that one
 * card alone, and nothing for a key the person may not see, a button or a
 * made-up key.
 */
test('a card the person may see opens alone in its own window', function () {
    $html = $this->actingAs(userWithRole('Team Member'))
        ->get(route('dashboard.window', ['tile' => 'needs']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="dashboard-window"')
        ->and($html)->not->toContain('x-data="hcHomeScreen"')
        ->and($html)->not->toContain('data-testid="dashboard-grid"');
});

test('a card the role may not see, a button or a made-up key is not found', function (string $tile) {
    $this->actingAs(userWithRole('Team Member'))
        ->get(route('dashboard.window', ['tile' => $tile]))
        ->assertNotFound();
})->with(['money', 'a-task', 'nonsense']);

test('a key outside the allowed shape never reaches the page', function () {
    $this->actingAs(userWithRole('Team Member'))
        ->get('/dashboard/window/'.str_repeat('a', 101))
        ->assertNotFound();
});

test('a guest is sent to sign in', function () {
    $this->get(route('dashboard.window', ['tile' => 'needs']))->assertRedirect(route('login'));
});

test('each card tile can pop out, float on top and open a new window at the window route', function () {
    $html = $this->actingAs(userWithRole('Team Member'))->get(route('dashboard'))->assertOk()->getContent();
    preg_match('/data-home="([^"]*)"/', $html, $match);
    $config = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

    expect($html)->toContain('popOut(')
        ->and($html)->toContain('floatOnTop(')
        ->and($html)->toContain('openWindow(')
        ->and($config['windowUrl'])->toBe(route('dashboard.window', ['tile' => '__TILE__']));
});
