<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * The running counts and problem lines of one asset import, kept apart from
 * the importer's logic. Problems hold a row number, a header and a reason
 * code only; unmapped values hold the words of the vocabulary columns
 * (status, category, condition, city, center, program), never a holder,
 * serial or note.
 */
final class AssetImportTally
{
    public int $read = 0;

    public int $created = 0;

    public int $updated = 0;

    public int $skipped = 0;

    public int $review = 0;

    public int $deferred = 0;

    public int $unmatchedHolders = 0;

    /** Closed custodies written for past holders. */
    public int $history = 0;

    /** Past holder names no employee matched (kept as a note). */
    public int $pastUnmatched = 0;

    /** Phone-line rows ("Number"), left to the SIM import. */
    public int $simLines = 0;

    /** Sold rows without their buyer, price or currency (with --approver). */
    public int $pendingSales = 0;

    /** @var array<string, int> disposal type value => assets taken out of the register */
    public array $disposed = [];

    /** @var array<string, int> status value => assets created */
    public array $byStatus = [];

    /** @var array<string, int> holder type value => custodies opened */
    public array $custodies = [];

    /** @var list<array{row: int, column: string, reason: string}> */
    public array $problems = [];

    /** @var array<string, array<string, int>> header => sheet word => rows */
    public array $unmapped = [];

    public function problem(int $row, string $column, string $reason): void
    {
        $this->problems[] = ['row' => $row, 'column' => $column, 'reason' => $reason];
    }
}
