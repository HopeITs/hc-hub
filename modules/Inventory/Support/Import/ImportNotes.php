<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * Builds an imported asset's notes the same way whichever tab comes first:
 * the city tab's own notes, then every "[Tab] …" line the tabs added, each
 * once, sorted. Lines another tab added before are recognised by their tab
 * tag; any other text in the notes is the asset's own and is kept as it is.
 */
final class ImportNotes
{
    /**
     * @param  string|null  $existing  the asset's notes now
     * @param  string|null  $own  the city tab's notes cell, used when the asset has no own notes yet
     * @param  list<string>  $lines  "[Tab] …" lines to add
     * @param  list<string>  $tabs  every tab name a line may be tagged with
     */
    public static function merge(?string $existing, ?string $own, array $lines, array $tabs): ?string
    {
        $pattern = '/^\[('.implode('|', array_map(fn (string $tab): string => preg_quote($tab, '/'), $tabs)).')\] /u';
        $kept = [];
        $tagged = [];

        foreach (preg_split('/\R/u', (string) $existing) ?: [] as $line) {
            if (preg_match($pattern, $line) === 1) {
                $tagged[] = $line;
            } else {
                $kept[] = $line;
            }
        }

        $kept = trim(implode("\n", $kept));
        $kept = $kept === '' ? trim((string) $own) : $kept;
        $tagged = array_values(array_unique([...$tagged, ...$lines]));
        sort($tagged, SORT_STRING);

        $notes = implode("\n", array_filter([$kept, ...$tagged], fn (string $line): bool => $line !== ''));

        return $notes === '' ? null : $notes;
    }
}
