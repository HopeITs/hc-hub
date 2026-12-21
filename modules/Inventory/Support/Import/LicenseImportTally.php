<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * The running counts of one licence import, kept apart from the importer's
 * logic. Counts and labels of places and programs only: never a key, a holder
 * or a `user` cell.
 */
final class LicenseImportTally
{
    public int $read = 0;

    public int $created = 0;

    public int $skipped = 0;

    public int $invalid = 0;

    public int $invalidExpired = 0;

    public int $invalidActivated = 0;

    public int $invalidOther = 0;

    public int $dateUnreadable = 0;

    public int $expired = 0;

    public int $soon = 0;

    public int $later = 0;

    public int $noDate = 0;

    public int $needed = 0;

    public int $notNeeded = 0;

    public int $needUnknown = 0;

    public int $holderMatched = 0;

    public int $holderLabelled = 0;

    public int $holderEmpty = 0;

    /** @var array<string, int> */
    public array $byProduct = [];

    /** @var array<string, int> */
    public array $cityMiss = [];

    /** @var array<string, int> */
    public array $programMiss = [];

    /** @var array<string, int> hash of a key => rows; discarded with the run, never stored or printed */
    public array $keyGroups = [];
}
