<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Modules\Core\Models\Center;

/**
 * Finds the center a sheet names within its city, by English or Arabic name
 * (folded, whitespace collapsed). Shared by the SIM and asset imports; call
 * load() at the start of a run so it reads the current rows.
 */
final class CenterResolver
{
    /** @var array<int, array<string, int>>|null city id => folded center name => id */
    private ?array $index = null;

    public function load(): void
    {
        $this->index = [];

        Center::query()->whereNotNull('city_id')->get(['id', 'name_en', 'name_ar', 'city_id'])
            ->each(function (Center $center): void {
                foreach ([$center->name_en, $center->name_ar] as $name) {
                    if (trim((string) $name) !== '') {
                        $this->index[(int) $center->city_id][$this->key((string) $name)] = $center->id;
                    }
                }
            });
    }

    /**
     * The center's id; null for an empty or unknown name, or without a city.
     */
    public function resolve(string $name, ?int $cityId): ?int
    {
        if (trim($name) === '' || $cityId === null) {
            return null;
        }

        if ($this->index === null) {
            $this->load();
        }

        return $this->index[$cityId][$this->key($name)] ?? null;
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
