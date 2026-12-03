<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * One MediaRequestWorkflow step was taken. Raised once per call, after it
 * commits; $from equals $to for steps that do not move the request (a draft,
 * a nudge, a comment). Notifications (M07) listen to this.
 */
final class MediaRequestStepTaken implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $context  step details, e.g. assignee_id, pack, comment_id
     */
    public function __construct(
        public readonly MediaRequest $request,
        public readonly string $step,
        public readonly ?MediaRequestStatus $from,
        public readonly MediaRequestStatus $to,
        public readonly ?int $actorEmployeeId,
        public readonly array $context = [],
    ) {}
}
