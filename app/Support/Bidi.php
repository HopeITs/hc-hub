<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Keeps a Latin or numeric run (an amount, a currency code, a donor or report name) in its own
 * direction when it is interpolated into a translated sentence. First-strong isolates are plain
 * characters, so the value stays escaped by `{{ }}` and no HTML enters the lang string.
 */
final class Bidi
{
    public static function isolate(string|int|float|null $value): string
    {
        return "\u{2068}{$value}\u{2069}";
    }
}
