<?php

declare(strict_types=1);

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Modules\Core\Models\User;
use Modules\Inventory\Support\Import\AssetImporter;
use Modules\Inventory\Support\Import\AssetImportReport;
use RuntimeException;

/**
 * Brings one tab of the legacy inventory sheet (a CSV export) in as assets
 * and custodies, through the asset Actions, as the account given with --as.
 * A row already imported is skipped, never updated, so the command can be run
 * again. The console and the --report file hold counts, sheet row numbers,
 * header names, reasons and the unmapped words of the vocabulary columns:
 * never a holder's name, a serial number, a note or a dropped column's value.
 */
class ImportAssets extends Command
{
    protected $signature = 'inventory:import
        {tab : The sheet tab the CSV was exported from (Aleppo, Damascus, Homs, Tartus, Latakia, Communication, Cameras, Study Zone Laptops or Extra Laptops)}
        {csv : Path of the CSV export of that tab}
        {--dry-run : Read and check the file, write nothing}
        {--report= : Write the problem rows (tab, row, column, reason) to this CSV file}
        {--as= : Email of the account the import acts as (inventory.import, and inventory.manage and inventory.assign in the cities of the file)}
        {--approver= : Email of a second account that approves the disposals of sold or disposed rows (inventory.approve-disposal; --as then needs inventory.dispose). Without it those rows are deferred}';

    protected $description = 'Import assets, custodies and disposals from one tab of the inventory sheet (CSV); rows already imported are skipped';

    public function handle(AssetImporter $importer): int
    {
        $email = trim((string) $this->option('as'));

        if ($email === '') {
            $this->components->error('Give --as=<email> of the account the import acts as (it needs inventory.import).');

            return self::FAILURE;
        }

        $actor = User::query()->where('email', $email)->first();

        if ($actor === null) {
            $this->components->error("No account has the email {$email}.");

            return self::FAILURE;
        }

        $approverEmail = trim((string) $this->option('approver'));
        $approver = $approverEmail === '' ? null : User::query()->where('email', $approverEmail)->first();

        if ($approverEmail !== '' && $approver === null) {
            $this->components->error("No account has the email {$approverEmail}.");

            return self::FAILURE;
        }

        $path = trim((string) $this->option('report'));

        try {
            $report = $importer->run((string) $this->argument('tab'), (string) $this->argument('csv'), $actor, (bool) $this->option('dry-run'), $approver);

            if ($path !== '') {
                $report->writeProblems($path);
            }
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->report($report);

        if ($path !== '') {
            $this->components->info("Problem rows written to {$path}.");
        } elseif ($report->problems !== []) {
            $this->components->info('Add --report=<file.csv> for the list of problem rows (tab, row, column, reason).');
        }

        if ($report->dryRun) {
            $this->components->info('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }

    private function report(AssetImportReport $r): void
    {
        $this->table(
            [$r->dryRun ? 'Would create' : 'Created', 'Updated', 'Skipped (already there)', 'Unmatched holders', 'Needs review (not imported)'],
            [[$r->created, $r->updated, $r->skipped, $r->unmatchedHolders, $r->needsReview]],
        );

        $this->components->twoColumnDetail("Tab {$r->tab}: rows read", (string) $r->rowsRead);

        foreach ($r->createdByStatus as $status => $count) {
            $this->components->twoColumnDetail("Created as {$status}", (string) $count);
        }

        foreach ($r->custodies as $type => $count) {
            $this->components->twoColumnDetail("Custodies opened ({$type})", (string) $count);
        }

        foreach ($r->disposed as $type => $count) {
            $this->components->twoColumnDetail(($type === 'sold' ? 'Sold' : ucfirst($type)).' through an approved disposal', (string) $count);
        }

        $this->components->twoColumnDetail('Deferred: sold or disposed (not imported, give --approver)', (string) $r->deferred);
        $this->components->twoColumnDetail('Pending sale records (buyer, price or currency missing)', (string) $r->pendingSales);
        $this->components->twoColumnDetail('Phone lines (not assets, left to the SIM import)', (string) $r->simLines);
        $this->components->twoColumnDetail('Past custodies added (earlier holders)', (string) $r->historyAdded);
        $this->components->twoColumnDetail('Past holders kept as a note (no single employee matched)', (string) $r->pastUnmatched);

        if ($r->problems !== []) {
            $counts = $r->problemCounts();
            $this->table(['Reason', 'Lines'], array_map(fn (string $reason, int $count): array => [$reason, $count], array_keys($counts), $counts));
        }

        foreach ($r->unmapped as $column => $words) {
            $this->components->warn("Unmapped values in {$column} (value: rows)");
            $this->table(['Value', 'Rows'], array_map(fn (int|string $word, int $count): array => [(string) $word, $count], array_keys($words), $words));
        }

        if ($r->droppedHeaders !== [] || $r->emptyHeaders > 0) {
            $this->components->warn('Columns not read: '.implode(', ', $r->droppedHeaders).($r->emptyHeaders > 0 ? " (+{$r->emptyHeaders} without a header)" : ''));
        }

        if ($r->unknownHeaders !== []) {
            $this->components->warn('Unknown columns ignored: '.implode(', ', $r->unknownHeaders));
        }
    }
}
