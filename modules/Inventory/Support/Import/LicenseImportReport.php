<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * What one run of the licence import did, as counts. It holds no key, no
 * holder name and no `user` cell; the only text in it is header names, product
 * names and the city and program labels the sheet used. The expiry and
 * holder counts cover every row that has a key, imported or skipped. `invalid`
 * is the rows with no key (empty, or a status word with no digit) and is split
 * by reason; the text of an unrecognised word is never kept.
 */
final readonly class LicenseImportReport
{
    /**
     * @param  array<string, int>  $byProduct  product => rows with a key
     * @param  array<string, int>  $unmatchedCities  label => rows
     * @param  array<string, int>  $unmatchedPrograms  label => rows
     * @param  list<string>  $droppedHeaders  credential columns that were not read
     * @param  list<string>  $unknownHeaders
     */
    public function __construct(
        public bool $dryRun,
        public int $rowsRead,
        public int $created,
        public int $skipped,
        public int $invalid,
        public int $invalidExpired,
        public int $invalidActivated,
        public int $invalidOther,
        public int $datesUnreadable,
        public array $byProduct,
        public int $expired,
        public int $expiringSoon,
        public int $later,
        public int $noDate,
        public int $distinctKeys,
        public int $largestKeyGroup,
        public int $needed,
        public int $notNeeded,
        public int $needUnknown,
        public int $holdersMatched,
        public int $holdersLabelled,
        public int $holdersEmpty,
        public array $unmatchedCities,
        public array $unmatchedPrograms,
        public array $droppedHeaders,
        public int $emptyHeaders,
        public array $unknownHeaders,
    ) {}
}
