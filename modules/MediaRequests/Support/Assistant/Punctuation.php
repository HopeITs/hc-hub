<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Assistant;

/**
 * Spacing and punctuation fixes that never change a word, in Arabic and
 * English. Runs locally and instantly, before (and without) the AI check.
 *
 *   "فارس : ب"   -> "فارس: ب"
 *   "مرحبا ,كيف" -> "مرحبا، كيف"
 *   "٢٠٢٦"       -> "2026"
 */
final class Punctuation
{
    /**
     * @return array{text: string, fixes: array<int, string>}
     */
    public function fix(string $text): array
    {
        $fixes = [];
        $apply = function (string $pattern, string|callable $to, string $what) use (&$text, &$fixes): void {
            $new = is_callable($to) ? preg_replace_callback($pattern, $to, $text) : preg_replace($pattern, $to, $text);

            if ($new !== null && $new !== $text) {
                $text = $new;
                $fixes[] = $what;
            }
        };

        $text = str_replace("\r\n", "\n", $text);

        $apply('/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', fn (array $m): string => (string) (mb_ord($m[0]) - (mb_ord($m[0]) >= 0x06F0 ? 0x06F0 : 0x0660)), 'numerals');
        $apply('/(\p{Arabic})\s*,\s*(?=\p{Arabic})/u', '$1، ', 'arabicComma');
        $apply('/[ \t]+([.,،؛;:!?؟)\]»])/u', '$1', 'spaceBefore');
        $apply('/([,،؛;!?؟])(?=[\p{L}])/u', '$1 ', 'spaceAfter');
        $apply('/(?<![\d.])([:.])(?=\p{Arabic})/u', '$1 ', 'spaceAfter');
        $apply('/(?<=\p{Ll})\.(?=\p{Lu}\p{Ll})/u', '. ', 'spaceAfter');
        $apply('/([(\[«])[ \t]+/u', '$1', 'brackets');
        $apply('/[ \t]{2,}/u', ' ', 'doubleSpace');
        $apply('/[ \t]+$/mu', '', 'trailing');
        $apply('/([،,؛;!?؟])\1+/u', '$1', 'repeated');

        return ['text' => trim($text), 'fixes' => array_values(array_unique($fixes))];
    }
}
