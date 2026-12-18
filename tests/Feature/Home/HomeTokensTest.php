<?php

use Illuminate\Support\Facades\Blade;

/**
 * The tokens hc-hr's dashboard styles read, as aliases of the hub's own tokens (resources/css/tokens.css).
 *
 * @return list<string>
 */
function homeAliasTokens(): array
{
    return ['ink-2', 'ink-3', 'card', 'line-soft', 'hover', 'soft', 'shell', 'surface', 'on-ink', 'backdrop'];
}

it('defines every token home.css reads, in light and in dark', function () {
    $css = file_get_contents(dirname(__DIR__, 3).'/resources/css/tokens.css');
    [$light, $dark] = explode('@layer theme {', $css, 2);

    foreach (homeAliasTokens() as $token) {
        expect($light)->toContain("--color-{$token}:")
            ->and($dark)->toContain("--color-{$token}:");
    }
});

it('only reads color tokens that exist in the hub', function () {
    $tokens = file_get_contents(dirname(__DIR__, 3).'/resources/css/tokens.css');
    $home = file_get_contents(dirname(__DIR__, 3).'/resources/css/home.css');

    preg_match_all('/var\(--(color-[a-z0-9-]+)/', $home, $used);

    foreach (array_unique($used[1]) as $name) {
        expect($tokens)->toContain("--{$name}:");
    }
});

it('is imported by app.css and keeps the hc-hr class names', function () {
    expect(file_get_contents(dirname(__DIR__, 3).'/resources/css/app.css'))->toContain("@import './home.css';");

    $home = file_get_contents(dirname(__DIR__, 3).'/resources/css/home.css');
    foreach (['.hc-home', '.hc-grid', '.hc-tile', '.hc-dock', '.hc-wctl'] as $class) {
        expect($home)->toContain($class);
    }
    expect($home)->not->toContain('.hc-ws');
});

it('renders the home icon, tile icon and wall clock', function () {
    expect(Blade::render('<x-home.ic name="check" />'))->toContain('data-icon="check"');
    expect(Blade::render('<x-home.ic name="nope" />'))->toContain('data-icon="nope"');

    expect(Blade::render('<x-home.tile-icon name="pin" />'))->toContain('dk-sym-pin');
    expect(Blade::render('<x-home.tile-icon name="cake" />'))->toContain('data-icon="cake"');

    $clock = Blade::render('<x-home.wall-clock :angles="[\'h\' => 30, \'m\' => 60, \'s\' => 90]" />');
    expect($clock)->toContain('hc-wall-face')->toContain('rotate(30 50 50)');
});
