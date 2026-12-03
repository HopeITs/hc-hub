<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Listeners;

use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Notifications\MediaRequestNotices;

/**
 * Turns a taken workflow step into the notices the old media app sent. A
 * failure to notify is reported and never undoes the step already committed.
 */
final class SendMediaRequestNotifications
{
    public function __construct(private readonly MediaRequestNotices $notices) {}

    public function handle(MediaRequestStepTaken $event): void
    {
        rescue(fn (): int => $this->notices->step($event), 0, report: true);
    }
}
