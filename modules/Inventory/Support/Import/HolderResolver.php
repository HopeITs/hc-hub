<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Modules\Hr\Models\Employee;

/**
 * Finds the employee a sheet names as a line's holder, by exact full name in
 * English or Arabic (folded, whitespace collapsed). Only a unique match counts:
 * an ambiguous or unknown name is null and the caller keeps the text as a
 * label. Reads HR once, never writes to it.
 */
final class HolderResolver
{
    /** @var array<string, list<int>>|null */
    private ?array $index = null;

    public function resolve(string $name): ?int
    {
        $key = $this->key($name);

        if ($key === '') {
            return null;
        }

        $ids = ($this->index ??= $this->build())[$key] ?? [];

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * @return array<string, list<int>>
     */
    private function build(): array
    {
        $index = [];

        Employee::query()->select(Employee::NameColumns)->lazyById(500)->each(function (Employee $employee) use (&$index): void {
            foreach ([$employee->first_name_en.' '.$employee->last_name_en, $employee->first_name_ar.' '.$employee->last_name_ar] as $name) {
                $key = $this->key($name);

                if ($key !== '' && ! in_array($employee->id, $index[$key] ?? [], true)) {
                    $index[$key][] = $employee->id;
                }
            }
        });

        return $index;
    }

    private function key(string $name): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }
}
