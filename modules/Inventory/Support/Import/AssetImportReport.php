<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * What one run of the asset import did, as counts, plus one problem line per
 * problem (sheet row, header, reason). It holds no holder name, serial
 * number, note or value of a dropped column; the only cell text in it is the
 * unmapped words of the vocabulary columns (status, category, condition,
 * city, center, program), which IT needs to extend ValueMap.
 */
final readonly class AssetImportReport
{
    /**
     * Reason code => the sentence the report file and the console print.
     * "needs review", "deferred" and "pending sale record" rows are not
     * imported; the others are.
     *
     * @var array<string, string>
     */
    public const array Reasons = [
        'unknown_column' => 'unknown column (not read)',
        'repeated_column' => 'second column for the same field (not read)',
        'credential_column' => 'credential-like column (dropped unread)',
        'status_empty' => 'needs review: status is empty',
        'unknown_status' => 'needs review: unknown status',
        'category_empty' => 'needs review: category is empty',
        'sim_line' => 'not an asset: a phone line (the SIM import brings it in)',
        'unknown_sale_state' => 'needs review: unknown word in the sold column',
        'unknown_category' => 'needs review: unknown category',
        'city_empty' => 'needs review: city is empty',
        'unknown_city' => 'needs review: unknown city',
        'other_city' => 'needs review: city of another tab',
        'unknown_center' => 'needs review: unknown center',
        'unknown_program' => 'needs review: unknown program',
        'duplicate_serial' => 'needs review: serial repeated in this tab',
        'serial_in_other_city' => 'needs review: serial already listed in an earlier city tab',
        'serial_rounded' => 'needs review: serial rounded by the spreadsheet (digits lost)',
        'row_taken' => 'needs review: this row was imported before with another serial',
        'refused' => 'needs review: refused by the register',
        'not_authorised' => 'needs review: the --as account may not do this',
        'deferred' => 'deferred: sold or disposed, waits for its disposal record',
        'pending_sale' => 'pending sale record: price, currency or buyer missing',
        'placed_elsewhere' => 'needs review: placed elsewhere by another tab (move it with a transfer)',
        'asset_changed' => 'needs review: changed in the register since another tab placed it',
        'location_differs' => 'location differs from the register: not moved',
        'past_unmatched' => 'past holder not matched: kept as a note on the asset',
        'unmatched_holder' => 'unmatched holder: kept as a label, in stock',
        'holder_refused' => 'holder inactive or in another city: kept as a label, in stock',
        'department_not_found' => 'team not found among the departments: kept as a label, in stock',
        'center_holder_without_center' => 'center holder without a center: kept as a label, in stock',
        'in_use_without_holder' => 'in use without a holder: in stock',
        'holder_on_not_used' => 'holder named on a Not Used row: kept as a label, in stock',
        'unknown_condition' => 'unknown condition: default used',
        'unreadable_date' => 'unreadable or future date: not used',
        'employee_missing' => 'needs review: employee not found in HR',
        'employee_no_city' => 'needs review: the employee has no city',
        'item_terminal' => 'needs review: sold or disposed items are not brought in as custody',
        'held_by_other' => 'not changed: the asset is held by someone else',
        'not_in_stock' => 'not changed: the asset is not in stock',
        'assign_refused' => 'not changed: the register refused the custody',
    ];

    /**
     * @param  array<string, int>  $createdByStatus  status value => assets created
     * @param  array<string, int>  $custodies  holder type value => custodies opened
     * @param  array<string, int>  $disposed  disposal type value => assets taken out through an approved disposal
     * @param  list<array{row: int, column: string, reason: string}>  $problems  reason = sentence
     * @param  array<string, array<string, int>>  $unmapped  header => sheet word => rows
     * @param  list<string>  $droppedHeaders  credential-like columns that were not read
     * @param  list<string>  $unknownHeaders
     */
    public function __construct(
        public bool $dryRun,
        public string $tab,
        public int $rowsRead,
        public int $created,
        public int $updated,
        public int $skipped,
        public int $needsReview,
        public int $deferred,
        public int $unmatchedHolders,
        public int $historyAdded,
        public int $pastUnmatched,
        public int $pendingSales,
        public int $simLines,
        public array $createdByStatus,
        public array $custodies,
        public array $disposed,
        public array $problems,
        public array $unmapped,
        public array $droppedHeaders,
        public int $emptyHeaders,
        public array $unknownHeaders,
        public int $matched = 0,
    ) {}

    /**
     * Problem lines per reason sentence.
     *
     * @return array<string, int>
     */
    public function problemCounts(): array
    {
        $counts = [];

        foreach ($this->problems as $problem) {
            $counts[$problem['reason']] = ($counts[$problem['reason']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Write the problem lines as CSV (tab, row, column, reason), with a
     * header row; row 1 is the sheet's header row.
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function writeProblems(string $path): void
    {
        File::ensureDirectoryExists(dirname($path));
        $handle = @fopen($path, 'w');

        if ($handle === false) {
            throw new RuntimeException("Cannot write {$path}");
        }

        try {
            fputcsv($handle, ['tab', 'row', 'column', 'reason'], escape: '');

            foreach ($this->problems as $problem) {
                fputcsv($handle, [$this->tab, $problem['row'], $problem['column'], $problem['reason']], escape: '');
            }
        } finally {
            fclose($handle);
        }
    }
}
