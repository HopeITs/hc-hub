<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

/**
 * The one definition of a SIM line's number (I15): how a typed or imported
 * number becomes the stored national form `09XXXXXXXX`, which operator owns
 * it, and which digits a search for it looks for. The register page, the
 * actions and the importer all go through here.
 */
final class SimNumber
{
    private const string ArabicIndicDigits = '٠١٢٣٤٥٦٧٨٩';

    private const string ExtendedArabicIndicDigits = '۰۱۲۳۴۵۶۷۸۹';

    /**
     * Operator by the first three digits of the stored number.
     *
     * @var array<string, string>
     */
    private const array Prefixes = [
        '092' => 'syriatel',
        '093' => 'syriatel',
        '098' => 'syriatel',
        '099' => 'syriatel',
        '094' => 'mtn',
        '095' => 'mtn',
        '096' => 'mtn',
    ];

    /**
     * The stored form (`09XXXXXXXX`) of a typed number, or null when it is not
     * a Syrian mobile number. Arabic-Indic digits are folded, spaces and signs
     * dropped, and `+963` / `00963` or a bare nine digits become `0…`.
     */
    public static function normalise(string $raw): ?string
    {
        $digits = self::digitsOnly($raw);

        if (strlen($digits) === 9 && str_starts_with($digits, '9')) {
            $digits = '0'.$digits;
        } elseif (($rest = self::withoutCountryCode($digits)) !== null) {
            $digits = '0'.ltrim($rest, '0');
        }

        return preg_match('/^09\d{8}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * The operator (a SimLine::OPERATORS value) a stored number belongs to;
     * null for a prefix no Syrian operator uses.
     */
    public static function operatorOf(string $normalised): ?string
    {
        return self::Prefixes[substr($normalised, 0, 3)] ?? null;
    }

    /**
     * The digits to look for when a search term may be a number: the typed
     * digits without a leading `0`, `963` or `00963`, so `933000001`,
     * `0933000001` and `+963 933 000 001` all find the same line, and a part
     * of a number finds it too. Empty when the term holds no digit.
     */
    public static function digits(string $term): string
    {
        $digits = self::digitsOnly($term);

        if (($rest = self::withoutCountryCode($digits)) !== null && str_starts_with($rest, '9')) {
            return $rest;
        }

        return str_starts_with($digits, '0') ? ltrim($digits, '0') : $digits;
    }

    /**
     * Only the digits of $raw, Arabic-Indic and Persian ones folded to 0-9.
     */
    private static function digitsOnly(string $raw): string
    {
        $folded = strtr($raw, [
            ...array_combine(mb_str_split(self::ArabicIndicDigits), range('0', '9')),
            ...array_combine(mb_str_split(self::ExtendedArabicIndicDigits), range('0', '9')),
        ]);

        return (string) preg_replace('/\D+/', '', $folded);
    }

    /**
     * What follows a leading `00963` or `963`; null when there is no country code.
     */
    private static function withoutCountryCode(string $digits): ?string
    {
        foreach (['00963', '963'] as $code) {
            if (str_starts_with($digits, $code)) {
                return substr($digits, strlen($code));
            }
        }

        return null;
    }
}
