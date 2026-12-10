<?php

use Modules\Core\Models\User;

/**
 * The UI unification (docs/hub-unification/08-ui-unification.md): hc-hr's look
 * (ui-hr.css) is on for everyone. Phase 8 removed the UI_SWITCH_* switches and
 * ui-shell.css (the entrance animations it turned off are gone at their source),
 * so every layout always carries ui-hr.
 */
function htmlTagOf(string $html): string
{
    preg_match('/<html\b[^>]*>/i', $html, $matches);

    return $matches[0] ?? '';
}

test('every layout marks the page with ui-hr', function () {
    expect(htmlTagOf($this->get(route('login'))->assertOk()->getContent()))->toContain('class="ui-hr"')
        ->and(htmlTagOf((string) $this->view('errors.404')))->toContain('class="ui-hr"');

    $this->actingAs(User::factory()->role('Team Member')->create());

    expect(htmlTagOf($this->get(route('dashboard'))->assertOk()->getContent()))->toContain('ui-hr')
        ->not->toContain('ui-shell');
});

test('the switches are gone: no config, no env key, no ui-shell stylesheet', function () {
    expect(config('ui-switch'))->toBeNull()
        ->and(file_exists(resource_path('css/ui-shell.css')))->toBeFalse()
        ->and(file_exists(config_path('ui-switch.php')))->toBeFalse()
        ->and(file_get_contents(base_path('.env.example')))->not->toContain('UI_SWITCH_');
});
