<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Console;

use App\Support\Modules\Contracts\ScheduleSource;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Media Requests' background jobs, at the times the media app ran them, in
 * the team's timezone: the deadline reminder each morning, and the media
 * manager's review alert every half hour in working hours.
 */
final class MediaRequestsSchedule implements ScheduleSource
{
    public function schedule(Schedule $schedule): void
    {
        $timezone = (string) config('media-requests.work.timezone');

        $schedule->command(SendDeadlineRemindersCommand::class)->dailyAt('08:30')->timezone($timezone)->withoutOverlapping()->onOneServer();
        $schedule->command(SendReviewAlertsCommand::class)->everyThirtyMinutes()->weekdays()->between('09:00', '17:30')
            ->timezone($timezone)->withoutOverlapping()->onOneServer();
    }
}
