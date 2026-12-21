<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * What one run of the SIM import did, as counts. It holds no phone number, no
 * holder name and no cell of a personal column; the only text in it is header
 * names and the city and center labels the sheet used.
 */
final readonly class SimImportReport
{
    /**
     * @param  array<string, int>  $createdByStatus  status value => lines created
     * @param  array<string, int>  $unmatchedCities  label => rows
     * @param  array<string, int>  $unmatchedCenters  label => rows
     * @param  list<string>  $droppedHeaders  credential columns that were not read
     * @param  list<string>  $unknownHeaders
     */
    public function __construct(
        public bool $dryRun,
        public int $rowsRead,
        public int $created,
        public int $updated,
        public int $skipped,
        public int $unmatchedHolders,
        public array $createdByStatus,
        public int $invalidNumbers,
        public int $duplicatesInFile,
        public int $needsReview,
        public array $unmatchedCities,
        public array $unmatchedCenters,
        public int $plansCreated,
        public int $planTextKept,
        public int $creditUnreadable,
        public int $balanceUnreadable,
        public int $operatorMismatches,
        public int $registeredNameRows,
        public array $droppedHeaders,
        public int $emptyHeaders,
        public array $unknownHeaders,
    ) {}
}
