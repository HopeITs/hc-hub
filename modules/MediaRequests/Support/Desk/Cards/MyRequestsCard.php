<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk\Cards;

use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * The viewer's own open requests (the list page's "open" stage), soonest
 * needed first.
 */
final class MyRequestsCard extends MediaCard
{
    public function key(): string
    {
        return 'mine';
    }

    public function route(): string
    {
        return 'media-requests.index';
    }

    public function allows(User $user): bool
    {
        return $user->employee_id !== null && $user->can('media-requests.view-own');
    }

    public function figures(User $user): array
    {
        $open = $this->open($user);

        return [
            $this->figure((string) __('media_requests_desk.figures.open'), $open->count(), 'active'),
            $this->figure((string) __('media_requests_desk.figures.late'), $open->filter(fn (MediaRequest $request): bool => $this->lists->isLate($request))->count(), 'critical'),
        ];
    }

    protected function records(User $user, string $search): Collection
    {
        return $this->open($user)->map(fn (MediaRequest $request): array => $this->requestRow($request))->values();
    }

    /**
     * @return Collection<int, MediaRequest>
     */
    private function open(User $user): Collection
    {
        return MediaRequest::query()
            ->with(['requester', 'assignee', 'program'])
            ->visibleTo($user)
            ->where('requester_id', $user->employee_id)
            ->whereIn('status', Status::values(Status::open()))
            ->orderByRaw('needed_by is null')
            ->orderBy('needed_by')
            ->orderBy('id')
            ->limit(self::RowLimit)
            ->get();
    }
}
