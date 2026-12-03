<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\MediaRequests\Support\MediaLists;

/**
 * The media requests that wait on a person, as a source of the "Waiting on
 * me" page. Rows and count come from MediaLists::waitingOn, the one reader
 * behind the module's approvals page and its Desk card.
 */
final class MediaRequestWorkItems implements WorkItemSource
{
    public function __construct(private readonly MediaLists $lists) {}

    public function key(): string
    {
        return 'media-requests';
    }

    public function label(): string
    {
        return (string) __('waiting.sources.media-requests');
    }

    public function allows(User $user): bool
    {
        return $this->lists->canHaveItems($user);
    }

    public function href(User $user): ?string
    {
        return Route::has('media-requests.approvals') ? route('media-requests.approvals') : null;
    }

    public function count(User $user): int
    {
        return $this->lists->waitingCount($user);
    }

    public function items(User $user): array
    {
        $items = [];

        foreach ($this->lists->waitingOn($user) as $group => $requests) {
            foreach ($requests as $request) {
                $items[] = [
                    'ref' => 'media-request-'.$request->id.'-'.$group,
                    'title' => $request->title,
                    'context' => __('media_requests_lists.approvals.groups.'.$group).' · '.$request->reference,
                    'href' => route('media-requests.show', $request),
                    'since' => $request->status_changed_at,
                    'urgent' => $this->lists->isLate($request),
                ];
            }
        }

        return $items;
    }
}
