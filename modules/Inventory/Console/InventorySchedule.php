<?php

declare(strict_types=1);

namespace Modules\Inventory\Console;

use App\Support\Modules\Contracts\ScheduleSource;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Inventory's background jobs: the three alert scanners (a hand-over nobody
 * confirmed, a transfer stuck in transit, a licence about to end) twice a day,
 * in the morning and at the start of the afternoon. `notifications:scan
 * inventory` queues them; the ledger makes a second run send nothing.
 */
final class InventorySchedule implements ScheduleSource
{
    public function schedule(Schedule $schedule): void
    {
        $schedule->command('notifications:scan inventory')->twiceDaily(7, 13)->withoutOverlapping()->onOneServer();
    }
}
