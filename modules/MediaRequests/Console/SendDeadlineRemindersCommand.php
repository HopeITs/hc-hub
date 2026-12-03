<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Notifications\MediaRequestNotices;
use Modules\MediaRequests\Support\WorkingHours;

/**
 * Deadline reminders, once a working day (MediaRequestsSchedule: 08:30, Damascus):
 *
 *   one working day before the needed-by date  "due tomorrow" to whoever holds the request
 *   on the needed-by date                      "due today" to whoever holds it
 *   after it, every working day                "overdue" to whoever holds it, the assignee and the media manager
 *
 * Paused (on hold) requests are skipped. A request is reminded at most once a
 * day (media_requests.last_reminded_on).
 */
final class SendDeadlineRemindersCommand extends Command
{
    protected $signature = 'media-requests:remind';

    protected $description = 'Remind whoever holds a media request before and after its needed-by date';

    public function handle(WorkingHours $hours, MediaRequestNotices $notices): int
    {
        $today = now()->setTimezone($hours->timezone())->startOfDay();

        if (! $hours->isWorkDay($today)) {
            $this->components->info('Not a working day: no reminders.');

            return self::SUCCESS;
        }

        $next = $hours->nextWorkDay($today);
        $sent = 0;

        $due = MediaRequest::query()
            ->whereIn('status', MediaRequestStatus::values(MediaRequestStatus::open()))
            ->where('status', '!=', MediaRequestStatus::OnHold->value)
            ->whereNotNull('needed_by')
            ->whereDate('needed_by', '<=', $next->toDateString())
            ->where(fn ($query) => $query->whereNull('last_reminded_on')->orWhereDate('last_reminded_on', '<', $today->toDateString()))
            ->with(['program'])
            ->orderBy('id')
            ->get();

        foreach ($due as $request) {
            $day = Carbon::parse($request->needed_by)->startOfDay();
            $kind = $day->lt($today) ? 'overdue' : ($day->eq($today) ? 'due_today' : 'due_soon');

            $notices->reminder($request, $kind, ['date' => ['date' => $day->toDateString()]]);
            $request->forceFill(['last_reminded_on' => $today->toDateString()])->saveQuietly();
            $sent++;
        }

        $this->components->info("Reminders sent for {$sent} media request(s).");

        return self::SUCCESS;
    }
}
