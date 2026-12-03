<?php

use Modules\Core\Models\User;

test('the app layout opens with a translated skip link that targets the page main', function (string $locale, string $label) {
    $user = User::factory()->create(['locale' => $locale]);

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toContain('data-skip-link')
        ->toContain('href="#main"')
        ->toContain($label)
        ->toMatch('/<main[^>]*id="main"[^>]*tabindex="-1"/')
        ->and(strpos($html, 'data-skip-link'))->toBeLessThan(strpos($html, 'data-app-shell'));
})->with([
    'english' => ['en', 'Skip to content'],
    'arabic' => ['ar', 'تخطَّ إلى المحتوى'],
]);
