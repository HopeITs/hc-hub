<?php

declare(strict_types=1);

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Modules\Inventory\Support\Import\SimImportReport;
use Modules\Inventory\Support\Import\SimLineImporter;
use RuntimeException;

/**
 * Brings the "Numbers" tab of the SIM sheet (a CSV export) in as SIM lines and
 * plans. A number that already exists is skipped, never updated, so the command
 * can be run again. The report holds counts and city and center labels only:
 * never a phone number, a holder name or a personal column.
 */
class ImportSims extends Command
{
    protected $signature = 'inventory:import-sims
        {csv : Path of the CSV export of the Numbers tab}
        {--dry-run : Read and check the file, write nothing}';

    protected $description = 'Import SIM lines and plans from the SIM sheet (CSV); existing numbers are skipped';

    public function handle(SimLineImporter $importer): int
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

    private function report(SimImportReport $r): void
    {
        $this->table(
            ['Created', 'Updated', 'Skipped (already there)', 'Unmatched holders'],
            [[$r->created, $r->updated, $r->skipped, $r->unmatchedHolders]],
        );

        $this->components->twoColumnDetail('Rows read', (string) $r->rowsRead);

        foreach ($r->createdByStatus as $status => $count) {
            $this->components->twoColumnDetail("Created as {$status}", (string) $count);
        }

        foreach ([
            'Invalid numbers (skipped)' => $r->invalidNumbers,
            'Duplicates in file (skipped)' => $r->duplicatesInFile,
            'Needs review: status unknown (not imported)' => $r->needsReview,
            'Plans created' => $r->plansCreated,
            'Plan text kept as note' => $r->planTextKept,
            'Credit limit unreadable' => $r->creditUnreadable,
            'Balance unreadable' => $r->balanceUnreadable,
            'Operator mismatches (chain MTN, other prefix)' => $r->operatorMismatches,
            'Rows with the registered-to name columns filled (not stored)' => $r->registeredNameRows,
        ] as $label => $count) {
            $this->components->twoColumnDetail($label, (string) $count);
        }

        foreach (['Unmatched cities' => $r->unmatchedCities, 'Unmatched centers' => $r->unmatchedCenters] as $title => $labels) {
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
