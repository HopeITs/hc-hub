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
     * A sheet value as compared.
     */
    private function key(string $value): string
    {
        $value = (string) preg_replace('/\s*-\s*/u', '-', trim((string) preg_replace('/\s+/u', ' ', $value)));

        return ArabicText::fold($value);
    }
}
