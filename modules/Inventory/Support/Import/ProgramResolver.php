<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Modules\Core\Models\Program;

/**
 * Finds the program a sheet names, by name, code or slug (folded, whitespace
 * collapsed). Only a unique match counts. Shared by the licence and asset
 * imports; call load() at the start of a run so it reads the current rows.
 */
final class ProgramResolver
{
    /** @var array<string, list<int>>|null folded program name, code or slug => ids */
    private ?array $index = null;

    public function load(): void
    {
        $this->index = [];

        Program::query()->get(['id', 'name', 'code', 'slug'])->each(function (Program $program): void {
            foreach ([$program->name, $program->code, $program->slug] as $label) {
                $key = $this->key((string) $label);

                if ($key !== '' && ! in_array($program->id, $this->index[$key] ?? [], true)) {
                    $this->index[$key][] = $program->id;
                }
            }
        });
    }

    /**
     * The program's id; null for an empty, unknown or ambiguous label.
     */
    public function resolve(string $label): ?int
    {
        if (trim($label) === '') {
            return null;
        }

        if ($this->index === null) {
            $this->load();
        }

        $ids = $this->index[$this->key($label)] ?? [];

        return count($ids) === 1 ? $ids[0] : null;
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
