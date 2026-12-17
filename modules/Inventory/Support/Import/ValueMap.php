<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Modules\Inventory\Enums\SimStatus;

/**
 * The one map from the legacy sheets' words to the module's enums (contracts
 * §1): matching is case-insensitive, trimmed, folds Arabic letter variants and
 * ignores spaces around a hyphen. The asset maps are added here by I10.
 */
final class ValueMap
{
    /**
     * Sheet value => status.
     *
     * @var array<string, SimStatus>
     */
    private const array SimStatuses = [
        'فعال' => SimStatus::Active,
        'فعال-هجين' => SimStatus::Hybrid,
        'ايقاف مؤقت' => SimStatus::Suspended,
        'ملغى' => SimStatus::Cancelled,
    ];

    public function simStatus(string $sheet): ?SimStatus
    {
        $key = $this->key($sheet);

        foreach (self::SimStatuses as $word => $status) {
            if ($this->key($word) === $key) {
                return $status;
            }
        }

        return null;
    }

    /**
     * The words the licence sheet's key column holds instead of a key:
     * "expired" or "activated" (also منتهي, مفعل), null for any other text.
     */
    public function keyMarker(string $sheet): ?string
    {
        $key = $this->key($sheet);

        return match (true) {
            in_array($key, ['expired', $this->key('منتهي'), $this->key('منتهية')], true) => 'expired',
            in_array($key, ['activated', 'active', $this->key('مفعل'), $this->key('مفعّل')], true) => 'activated',
            default => null,
        };
    }

    /**
     * The licence sheet's "inNeed?" cell: yes / نعم is true, no / لا is false,
     * empty is true; any other word is true with `known` false so the caller
     * can count it.
     *
     * @return array{needed: bool, known: bool}
     */
    public function inNeed(string $sheet): array
    {
        $key = $this->key($sheet);

        return match (true) {
            $key === '' => ['needed' => true, 'known' => true],
            in_array($key, ['yes', 'y', $this->key('نعم')], true) => ['needed' => true, 'known' => true],
            in_array($key, ['no', 'n', $this->key('لا')], true) => ['needed' => false, 'known' => true],
            default => ['needed' => true, 'known' => false],
        };
    }

    /**
     * A sheet value as compared.
     */
    private function key(string $value): string
    {
        $value = (string) preg_replace('/\s*-\s*/u', '-', trim((string) preg_replace('/\s+/u', ' ', $value)));

        return ArabicText::fold($value);
    }
}
