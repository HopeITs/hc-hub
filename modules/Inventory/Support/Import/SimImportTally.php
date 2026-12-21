<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

/**
 * The running counts of one SIM import, kept apart from the importer's logic.
 */
final class SimImportTally
{
    public int $read = 0;

    public int $created = 0;

    public int $skipped = 0;

    public int $holders = 0;

    public int $invalid = 0;

    public int $duplicates = 0;

    public int $review = 0;

    public int $plansCreated = 0;

    public int $planText = 0;

    public int $credit = 0;

    public int $balance = 0;

    public int $mismatch = 0;

    public int $registered = 0;

    /** @var array<string, int> */
    public array $byStatus = [];

    /** @var array<string, int> */
    public array $cityMiss = [];

    /** @var array<string, int> */
    public array $centerMiss = [];
}
