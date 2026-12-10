<?php

use Modules\Core\Models\User;

/**
 * Phase 2 of the UI unification (docs/hub-unification/08-ui-unification.md):
 * hc-hr's foundation is scoped under html.ui-hr, which every layout adds only
 * while UI_SWITCH_FOUNDATION is on.
 */
function htmlTagOf(string $html): string
{
    preg_match('/<html\b[^>]*>/i', $html, $matches);

    return $matches[0] ?? '';
}

test('the foundation switch is off unless .env turns it on', function () {
    expect(config('ui-switch.foundation'))->toBeFalse();
});

test('every layout marks the page with ui-hr while the foundation switch is on', function () {
    config(['ui-switch.foundation' => true]);

    expect(htmlTagOf($this->get(route('login'))->assertOk()->getContent()))->toContain('class="ui-hr"')
        ->and(htmlTagOf((string) $this->view('errors.404')))->toContain('class="ui-hr"');

    $this->actingAs(User::factory()->role('Team Member')->create());

    expect(htmlTagOf($this->get(route('dashboard'))->assertOk()->getContent()))->toContain('class="ui-hr"');
});

test('no layout marks the page with ui-hr while the foundation switch is off', function () {
    config(['ui-switch.foundation' => false]);

    expect(htmlTagOf($this->get(route('login'))->assertOk()->getContent()))->not->toContain('ui-hr');

    $this->actingAs(User::factory()->role('Team Member')->create());

    expect(htmlTagOf($this->get(route('dashboard'))->assertOk()->getContent()))->not->toContain('ui-hr');
});

test('every phase 2 rule is scoped under ui-hr, so the switch off leaves the site as it was', function () {
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/ui-hr.css')));

    preg_match_all('/([^{};]+)\{/', $css, $matches);
    $selectors = array_map('trim', $matches[1]);
    $unscoped = array_values(array_filter($selectors, fn (string $selector): bool => ! str_starts_with($selector, '@') && ! str_contains($selector, '.ui-hr')));

    expect($selectors)->not->toBeEmpty()
        ->and($unscoped)->toBe([]);
});

test('the app layout marks the page with ui-shell only while the shell switch is on', function () {
    $this->actingAs(User::factory()->role('Team Member')->create());

    config(['ui-switch.shell' => true]);
    expect(htmlTagOf($this->get(route('dashboard'))->assertOk()->getContent()))->toContain('ui-shell');

    config(['ui-switch.shell' => false]);
    expect(htmlTagOf($this->get(route('dashboard'))->assertOk()->getContent()))->not->toContain('ui-shell');
});

test('every phase 3 rule is scoped under ui-shell, so the switch off leaves the site as it was', function () {
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/ui-shell.css')));

    preg_match_all('/([^{};]+)\{/', $css, $matches);
    $selectors = array_merge(...array_map(fn (string $list): array => array_map('trim', explode(',', $list)), $matches[1]));
    $unscoped = array_values(array_filter($selectors, fn (string $selector): bool => ! str_starts_with($selector, '@') && ! str_starts_with($selector, '.ui-shell ')));

    expect($selectors)->not->toBeEmpty()
        ->and($unscoped)->toBe([]);
});
