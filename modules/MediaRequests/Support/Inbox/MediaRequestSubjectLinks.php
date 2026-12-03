<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Inbox;

use App\Support\Modules\Contracts\SubjectLinkSource;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;

/**
 * Where media request records lead from a notification or an activity row
 * (App\Notifications\SubjectLinks): a request and its comments open the
 * request page.
 */
final class MediaRequestSubjectLinks implements SubjectLinkSource
{
    public function handles(string $type): bool
    {
        return in_array($type, ['media_request', 'media_request_comment'], true);
    }

    public function routeFor(string $type, int $id): ?string
    {
        $requestId = $type === 'media_request'
            ? MediaRequest::query()->whereKey($id)->value('id')
            : MediaRequestComment::query()->whereKey($id)->value('media_request_id');

        return $requestId === null ? null : route('media-requests.show', (int) $requestId);
    }
}
