<?php

use App\Support\PrintPalette;

/**
 * The light-theme design tokens of resources/css/tokens.css (everything before
 * the .dark block), name => the colour each one resolves to.
 *
 * @return array<string, string>
 */
function lightTokens(): array
{
    [$light] = explode('.dark {', file_get_contents(dirname(__DIR__, 2).'/resources/css/tokens.css'), 2);

    preg_match_all('/^\s*(--color-[a-z0-9-]+):\s*([^;]+);$/m', $light, $matches);

    $tokens = array_combine($matches[1], array_map('trim', $matches[2]));

    return array_map(fn (string $value): string => resolvedColour($value, $tokens), $tokens);
}

/**
 * A token's colour as the browser ends up with it: hc-hr's palette names most
 * colours by another token (`var(--color-grey-ink)`) or mixes one with white
 * (`color-mix(in srgb, var(--color-grey-line) 50%, white)`), and the printed
 * page can only carry the hex that comes out.
 *
 * @param  array<string, string>  $tokens
 */
function resolvedColour(string $value, array $tokens, int $depth = 0): string
{
    if ($depth > 10) {
        return $value;
    }

    if (preg_match('/^var\((--[a-z0-9-]+)\)$/', $value, $match)) {
        return isset($tokens[$match[1]]) ? resolvedColour($tokens[$match[1]], $tokens, $depth + 1) : $value;
    }

    if (preg_match('/^color-mix\(in srgb,\s*(.+?)\s+(\d+)%,\s*(.+)\)$/', $value, $match)) {
        $first = resolvedColour($match[1], $tokens, $depth + 1);
        $second = resolvedColour($match[3] === 'white' ? '#ffffff' : $match[3], $tokens, $depth + 1);

        if (! preg_match('/^#[0-9a-f]{6}$/i', $first) || ! preg_match('/^#[0-9a-f]{6}$/i', $second)) {
            return $value;
        }

        $share = (int) $match[2] / 100;
        $channels = array_map(
            fn (int $channel): string => sprintf('%02x', (int) round(hexdec(substr($first, $channel, 2)) * $share + hexdec(substr($second, $channel, 2)) * (1 - $share))),
            [1, 3, 5],
        );

        return '#'.implode('', $channels);
    }

    return $value;
}

test('every token-named print colour equals its design token in the stylesheet', function () {
    $tokens = lightTokens();
    $drifted = [];

    foreach (PrintPalette::TOKENS as $constant => $token) {
        if (($tokens[$token] ?? null) !== constant(PrintPalette::class.'::'.$constant)) {
            $drifted[$constant] = [constant(PrintPalette::class.'::'.$constant), $tokens[$token] ?? null];
        }
    }

    expect($drifted)->toBe([]);
});

test('every print colour is either mapped to a design token or marked print-only', function () {
    $unmapped = array_filter(
        array_keys((new ReflectionClass(PrintPalette::class))->getConstants()),
        fn (string $name): bool => $name !== 'TOKENS'
            && ! array_key_exists($name, PrintPalette::TOKENS)
            && ! str_starts_with($name, 'Print'),
    );

    expect($unmapped)->toBe([]);
});
