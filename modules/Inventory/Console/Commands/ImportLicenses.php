<?php

declare(strict_types=1);

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Modules\Inventory\Support\Import\LicenseImporter;
use Modules\Inventory\Support\Import\LicenseImportReport;
use RuntimeException;

/**
 * Brings the "Kasper" tab of the licences sheet (a CSV export) in as licences.
 * A row already imported is skipped, never updated, so the command can be run
 * again. The report holds counts and product, city and program labels only:
 * never a key, a holder name or a `user` value.
 */
class ImportLicenses extends Command
{
    protected $signature = 'inventory:import-licenses
        {csv : Path of the CSV export of the Kasper tab}
        {--dry-run : Read and check the file, write nothing}';

    protected $description = 'Import software licences from the Kasper tab (CSV); rows already imported are skipped';

    public function handle(LicenseImporter $importer): int
    {
        try {
            $report = $importer->run((string) $this->argument('csv'), (bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->report($report);

        if ($report->dryRun) {
            $this->components->info('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }

    private function report(LicenseImportReport $r): void
    {
        $this->table(
            [$r->dryRun ? 'Would create' : 'Created', 'Skipped (already there)', 'Invalid (no key)', 'Dates unreadable'],
            [[$r->created, $r->skipped, $r->invalid, $r->datesUnreadable]],
        );

        $this->components->twoColumnDetail('Rows read', (string) $r->rowsRead);

        foreach ($r->byProduct as $product => $count) {
            $this->components->twoColumnDetail("Product {$product}", (string) $count);
        }

        foreach ([
            'No key: empty cell' => $r->invalid - $r->invalidExpired - $r->invalidActivated - $r->invalidOther,
            'No key: word "expired"' => $r->invalidExpired,
            'No key: word "activated"' => $r->invalidActivated,
            'No key: another word' => $r->invalidOther,
            'Expired' => $r->expired,
            'Expiring within 30 days' => $r->expiringSoon,
            'Expiring later' => $r->later,
            'No date' => $r->noDate,
            'Distinct keys' => $r->distinctKeys,
            'Largest group of rows sharing one key' => $r->largestKeyGroup,
            'Still needed: yes (or empty)' => $r->needed,
            'Still needed: no' => $r->notNeeded,
            'Still needed: unknown value (counted as yes)' => $r->needUnknown,
            'Holders matched to an employee' => $r->holdersMatched,
            'Holders kept as a label' => $r->holdersLabelled,
            'Rows without a holder' => $r->holdersEmpty,
        ] as $label => $count) {
            $this->components->twoColumnDetail($label, (string) $count);
        }

        foreach (['Unmatched cities' => $r->unmatchedCities, 'Unmatched programs' => $r->unmatchedPrograms] as $title => $labels) {
            if ($labels !== []) {
                $this->components->warn($title.' (value: rows)');
                $this->table(['Value', 'Rows'], array_map(fn (string $label, int $count): array => [$label, $count], array_keys($labels), $labels));
            }
        }

        if ($r->droppedHeaders !== [] || $r->emptyHeaders > 0) {
            $this->components->warn('Columns not read: '.implode(', ', $r->droppedHeaders).($r->emptyHeaders > 0 ? " (+{$r->emptyHeaders} without a header)" : ''));
        }

        if ($r->unknownHeaders !== []) {
            $this->components->warn('Unknown columns ignored: '.implode(', ', $r->unknownHeaders));
        }
    }
}
