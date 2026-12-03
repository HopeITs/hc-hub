<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Carbon\CarbonInterface;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Request references: MR-{service}-{yy}-{0001}, numbered per service and
 * year, deleted requests included so a number is never reused. Two people
 * filing at once can read the same number; the unique index rejects the
 * second and MediaRequestWorkflow retries with the next one.
 */
final class MediaRequestReference
{
    public static function next(string $service, ?CarbonInterface $at = null): string
    {
        $stem = 'MR-'.$service.'-'.($at ?? now())->format('y').'-';

        $last = MediaRequest::withTrashed()
            ->where('reference', 'like', $stem.'%')
            ->orderByDesc('reference')
            ->value('reference');

        $number = $last === null ? 1 : ((int) substr((string) $last, strlen($stem))) + 1;

        return $stem.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }
}
