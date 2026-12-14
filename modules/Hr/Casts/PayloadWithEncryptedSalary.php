<?php

declare(strict_types=1);

namespace Modules\Hr\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Modules\Hr\Support\SalaryCipher;

/**
 * An array column (a recruitment request's draft, a frozen version, an event's
 * list of changes) whose salary is stored as ciphertext, like every other pay
 * figure (EncryptedSalary).
 *
 * Every `salary_amount` key, at any depth, is encrypted on write and read back
 * as written: a figure for a draft or a snapshot, and its `from` and `to` for
 * an edit's list of changes (`changes.salary_amount`). The rest of the array
 * is stored as plain JSON, as the `array` cast stores it.
 *
 * A value already carrying a ciphertext envelope is never encrypted twice, and
 * one this host cannot decrypt reads as null rather than as the envelope.
 *
 * @implements CastsAttributes<array<mixed>|null, mixed>
 */
class PayloadWithEncryptedSalary implements CastsAttributes
{
    public const string Key = 'salary_amount';

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? self::decryptIn($decoded) : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        $array = is_array($value) ? $value : (array) json_decode((string) $value, true);

        return [$key => json_encode(self::encryptIn($array), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    }

    /**
     * Encrypt every salary figure in an array (for the cast, and for plain rows
     * already on file: hub:import-hr, the migration).
     *
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    public static function encryptIn(array $array): array
    {
        return self::walk($array, function (mixed $figure): mixed {
            $cipher = app(SalaryCipher::class);

            if ($figure === null || $figure === '' || is_array($figure) || $cipher->looksEncrypted((string) $figure)) {
                return $figure;
            }

            return $cipher->encrypt((string) $figure);
        });
    }

    /**
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    public static function decryptIn(array $array): array
    {
        return self::walk($array, function (mixed $figure): mixed {
            $cipher = app(SalaryCipher::class);

            if (! is_string($figure) || ! $cipher->looksEncrypted($figure)) {
                return $figure;
            }

            $plain = $cipher->decrypt($figure);

            return $plain === null ? null : (is_numeric($plain) && ! str_contains($plain, '.') ? (int) $plain : $plain);
        });
    }

    /**
     * Apply $convert to every salary figure: the value of a `salary_amount`
     * key, or the `from` and `to` of one that holds a change.
     *
     * @param  array<mixed>  $array
     * @param  callable(mixed): mixed  $convert
     * @return array<mixed>
     */
    private static function walk(array $array, callable $convert): array
    {
        foreach ($array as $key => $value) {
            if ($key === self::Key) {
                $array[$key] = is_array($value)
                    ? array_merge($value, array_map($convert, array_intersect_key($value, ['from' => true, 'to' => true])))
                    : $convert($value);

                continue;
            }

            if (is_array($value)) {
                $array[$key] = self::walk($value, $convert);
            }
        }

        return $array;
    }
}
