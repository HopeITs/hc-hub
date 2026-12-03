<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Contracts\PositionSeats;

/**
 * Repair: recompute `positions.exist_emp` from the contracts that hold a seat
 * (active and not a draft, the rule PositionSeats keeps it to). For a counter
 * that drifted: an import, a write outside the contract Actions, a terminated
 * contract whose seat was never freed. Idempotent: a second run reports
 * nothing. Never touches max_emp.
 *
 * `--check` is the weekly guard (HrSchedule): it writes nothing, lists the
 * positions whose counter is off and those holding more people than max_emp,
 * logs them, and exits 1 when there is any. A bulk import or a raw query is
 * what the contract Actions cannot see.
 */
class RecountPositionSeatsCommand extends Command
{
    protected $signature = 'positions:recount-seats
        {--dry-run : Report the differences without writing them}
        {--check : Write nothing; also list positions over max_emp, log them, and exit 1 when anything is off}';

    protected $description = 'Recompute exist_emp from active non-draft contracts and print every position that was off';

    public function handle(): int
    {
        $check = (bool) $this->option('check');
        $dryRun = (bool) $this->option('dry-run') || $check;
        $changed = 0;
        /** @var list<array{position: int, stored: int, actual: int, max_emp: int}> $drifted */
        $drifted = [];

        Position::query()->select(['id'])->chunkById(200, function (Collection $positions) use ($dryRun, &$changed, &$drifted): void {
            foreach ($positions as $row) {
                $diff = DB::transaction(fn (): ?array => PositionSeats::recount((int) $row->id, ! $dryRun));

                if ($diff !== null) {
                    $changed++;
                    $drifted[] = ['position' => (int) $row->id, 'stored' => $diff['stored'], 'actual' => $diff['actual'], 'max_emp' => $diff['max']];
                    $this->line("Position #{$row->id}: exist_emp {$diff['stored']} -> {$diff['actual']} (max_emp {$diff['max']})");
                }
            }
        });

        if ($check) {
            return $this->reportCheck($drifted, PositionSeats::overCapacity());
        }

        $this->components->info($dryRun
            ? "Dry run: {$changed} position(s) would change. Nothing was written."
            : "{$changed} position(s) corrected.");

        return self::SUCCESS;
    }

    /**
     * @param  list<array{position: int, stored: int, actual: int, max_emp: int}>  $drifted
     * @param  list<array{position: int, actual: int, max_emp: int}>  $overCapacity
     */
    private function reportCheck(array $drifted, array $overCapacity): int
    {
        foreach ($overCapacity as $over) {
            $this->line("Position #{$over['position']}: {$over['actual']} people hold it, max_emp {$over['max_emp']} (over capacity)");
        }

        if ($drifted === [] && $overCapacity === []) {
            $this->components->info('Every seat counter matches its contracts and no position is over capacity.');

            return self::SUCCESS;
        }

        Log::warning('positions:recount-seats --check found positions that disagree with their contracts', [
            'counter_off' => $drifted,
            'over_capacity' => $overCapacity,
        ]);

        $this->components->error(count($drifted).' counter(s) off, '.count($overCapacity).' position(s) over capacity. Nothing was written; run without --check to repair the counters.');

        return self::FAILURE;
    }
}
