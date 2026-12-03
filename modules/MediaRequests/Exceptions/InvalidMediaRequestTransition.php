<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Exceptions;

use DomainException;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * A workflow step was asked for in a status it cannot leave from (e.g.
 * starting work on a request still waiting for approval). Raised before any
 * authorization, so a stale screen gets this rather than a 403.
 */
final class InvalidMediaRequestTransition extends DomainException
{
    public function __construct(
        public readonly ?MediaRequestStatus $status,
        public readonly string $step,
    ) {
        parent::__construct(__('media_requests.errors.illegal_transition', ['step' => $step, 'status' => $status?->value]));
    }

    public static function from(?MediaRequest $request, string $step): self
    {
        return new self($request?->status, $step);
    }
}
