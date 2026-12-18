<?php

declare(strict_types=1);

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Modules\Core\Models\User;
use Modules\Inventory\Support\Import\AssetImportReport;
use Modules\Inventory\Support\Import\EmployeeItemsMigrator;
use RuntimeException;

/**
 * Brings HR's `employee_items` in as assets with custody, through the asset
 * Actions, as the account given with --as. Rows already done change nothing,
 * so the command can be run again. The console and the --report file hold
 * counts, row ids, column names and reasons: never a name, a serial, a note.
 * `employee_items` itself is only read.
 */
class MigrateEmployeeItems extends Command
{
    protected $signature = 'inventory:migrate-employee-items
        {--dry-run : Read and check the rows, write nothing}
        {--report= : Write the problem rows (source, row, column, reason) to this CSV file}
        {--as= : Email of the account the migration acts as (inventory.import, and inventory.manage and inventory.assign in the employees\' cities)}';

    protected $description = 'Bring the HR employee_items rows in as assets with an open custody on the employee; rows already done are skipped';

    public function handle(EmployeeItemsMigrator $migrator): int
    {
        $email = trim((string) $this->option('as'));

        if ($email === '') {
            $this->components->error('Give --as=<email> of the account the migration acts as (it needs inventory.import).');

            return self::FAILURE;
        }

        $actor = User::query()->where('email', $email)->first();

        if ($actor === null) {
            $this->components->error("No account has the email {$email}.");

            return self::FAILURE;
        }

        $path = trim((string) $this->option('report'));

        try {
            $report = $migrator->run($actor, (bool) $this->option('dry-run'));

            if ($path !== '') {
                $report->writeProblems($path);
            }
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->summary($report);

        if ($path !== '') {
            $this->components->info("Problem rows written to {$path}.");
        } elseif ($report->problems !== []) {
            $this->components->info('Add --report=<file.csv> for the list of problem rows (source, row, column, reason).');
        }

        if ($report->dryRun) {
            $this->components->info('Dry run: nothing was saved.');
        }

        return self::SUCCESS;
    }

    private function summary(AssetImportReport $r): void
    {
        $this->table(
            [$r->dryRun ? 'Would create' : 'Created', 'Matched by serial', 'Custodies opened', 'Skipped (already there or not changed)', 'Needs review (not written)'],
            [[$r->created, $r->matched, $r->custodies['employee'] ?? 0, $r->skipped, $r->needsReview]],
        );

        $this->components->twoColumnDetail('employee_items rows read', (string) $r->rowsRead);

        foreach ($r->createdByStatus as $status => $count) {
            $this->components->twoColumnDetail("Created as {$status}", (string) $count);
        }

        if ($r->problems !== []) {
            $counts = $r->problemCounts();
            $this->table(['Reason', 'Lines'], array_map(fn (string $reason, int $count): array => [$reason, $count], array_keys($counts), $counts));
        }

        foreach ($r->unmapped as $column => $words) {
            $this->components->warn("Unmapped values in {$column} (value: rows)");
            $this->table(['Value', 'Rows'], array_map(fn (int|string $word, int $count): array => [(string) $word, $count], array_keys($words), $words));
        }
    }
}
