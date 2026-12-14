<?php

use Modules\Hr\Support\HelpTopics;

/**
 * Page help (hc-hr D3): every page carries the help panel, opened from the
 * Help menu, with this page's topics first.
 */
test('every topic is written in English and Arabic', function () {
    foreach (array_keys(HelpTopics::TOPICS) as $topic) {
        foreach (HelpTopics::translationKeys($topic) as $key) {
            foreach (['en', 'ar'] as $locale) {
                expect(__($key, [], $locale))->not->toBe($key, "{$key} [{$locale}]");
            }
        }
    }
});

test('every page the topics name exists in the hub', function () {
    foreach (array_keys(HelpTopics::ROUTES) as $route) {
        expect(Route::has($route))->toBeTrue($route);
    }
});

test('the leave page carries the panel with its own topics first, and the help menu opens it', function () {
    $this->actingAs(userWithRole(config('access-control.administrator_roles')[0]))
        ->get(route('hr.leave.index'))
        ->assertOk()
        ->assertSee('data-help-open', false)
        ->assertSee('data-test="help-panel"', false)
        ->assertSee(__('help.topics.leave-units.title'));

    expect(HelpTopics::keysForRoute('hr.leave.index'))->toBe(['leave-units', 'leave-balance']);
});
