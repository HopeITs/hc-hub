<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

final class LegacyHrActivityChanges
{
    /** @return array<string, mixed> */
    public static function decode(?string $properties): array
    {
        $data = json_decode((string) $properties, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function pairs(array $properties): array
    {
        $old = is_array($properties['old'] ?? null) ? $properties['old'] : [];
        $new = is_array($properties['attributes'] ?? null) ? $properties['attributes'] : [];
        $changes = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            $changes[(string) $field] = [$old[$field] ?? null, $new[$field] ?? null];
        }

        return $changes;
    }
}
