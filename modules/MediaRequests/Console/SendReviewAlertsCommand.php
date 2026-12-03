<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Console;

use Illuminate\Console\Command;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Notifications\MediaRequestNotices;
use Modules\MediaRequests\Support\WorkingHours;

/**
 * A result that has waited half a working day (media-requests.review_alert_minutes)
 * for the media manager's check tells the media manager, once each time a
 * result is sent (media_requests.review_alerted_at). MediaRequestsSchedule runs
 * it every half hour in working hours.
 */
final class SendReviewAlertsCommand extends Command
{
    protected $signature = 'media-requests:review-alert';

    protected $description = 'Tell the media manager when a result has waited half a working day for their check';

    public function handle(WorkingHours $hours, MediaRequestNotices $notices): int
    {
        $threshold = (int) config('media-requests.review_alert_minutes', 240);
        $sent = 0;

        $waiting = MediaRequest::query()
            ->where('status', MediaRequestStatus::InternalReview->value)
            ->whereNotNull('status_changed_at')
            ->where(fn ($query) => $query->whereNull('review_alerted_at')->orWhereColumn('review_alerted_at', '<', 'status_changed_at'))
            ->with(['program'])
            ->orderBy('id')
            ->get();

        foreach ($waiting as $request) {
            if ($hours->workMinutesBetween($request->status_changed_at) < $threshold) {
                continue;
            }

            $notices->reminder($request, 'review_waiting');
            $request->forceFill(['review_alerted_at' => now()])->saveQuietly();
            $sent++;
        }

        $this->components->info("Review alerts sent for {$sent} media request(s).");

        return self::SUCCESS;
    }
}
