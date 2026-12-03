<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;

test('a plain-text button label sits in bdi, a label with markup is left alone', function () {
    view()->share('errors', new ViewErrorBag);

    $plain = Blade::render('<x-ui.button>Export CSV</x-ui.button>');
    $markup = Blade::render('<x-ui.button><span data-x>Export</span></x-ui.button>');

    expect($plain)->toContain('<bdi>Export CSV</bdi>')
        ->and($markup)->not->toContain('<bdi>')
        ->and($markup)->toContain('data-x');
});

test('the gantt day unit exists in both locales and is not the English letter in Arabic', function () {
    expect(trans('gantt.day_short', [], 'en'))->toBe('d')
        ->and(trans('gantt.day_short', [], 'ar'))->not->toBe('gantt.day_short')->not->toBe('d');
});

test('the field focus ring is a solid ink ring, not a faint halo', function () {
    $css = file_get_contents(dirname(__DIR__, 2).'/resources/css/tokens.css');

    expect($css)->not->toMatch('/--color-focus-ring:[^;]*12%/');
});
