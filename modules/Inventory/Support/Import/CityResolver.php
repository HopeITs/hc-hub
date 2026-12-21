<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Modules\Core\Models\City;

/**
 * Finds the city a sheet names, by English name or by slug (folded, whitespace
 * collapsed). The nationwide pseudo-city is never matched. Shared by the SIM
 * and licence imports; call load() at the start of a run so it reads the
 * current rows.
 */
final class CityResolver
{
    /** @var array<string, int>|null folded city name or slug => id */
    private ?array $index = null;

    public function load(): void
    {
        $this->index = [];

        $cities = City::query()->where('slug', '!=', City::NATIONAL_SLUG)->get(['id', 'name_en', 'slug']);

        foreach ($cities as $city) {
            $this->index[$this->key((string) $city->slug)] = $city->id;
        }

        foreach ($cities as $city) {
            $this->index[$this->key((string) $city->name_en)] = $city->id;
        }
    }

    public function resolve(string $label): ?int
    {
        if (trim($label) === '') {
            return null;
        }

        if ($this->index === null) {
            $this->load();
        }

        return $this->index[$this->key($label)] ?? null;
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
