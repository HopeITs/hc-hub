<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk\Cards;

use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * What waits on the viewer: the approvals page's groups, flattened, the
 * longest wait first. Its count is the page's count (MediaLists::waitingOn).
 */
final class WaitingOnMeCard extends MediaCard
{
    public function key(): string
    {
        return 'waiting';
    }

    public function route(): string
    {
        return 'media-requests.approvals';
    }

    public function allows(User $user): bool
    {
        return $this->lists->canHaveItems($user);
    }

    public function icon(): string
    {
        return 'check';
    }

    public function figures(User $user): array
    {
        $requests = $this->waiting($user);

        return [
            $this->figure((string) __('media_requests_desk.figures.waiting'), $requests->count(), $requests->isNotEmpty() ? 'warn' : 'neutral'),
            $this->figure((string) __('media_requests_desk.figures.late'), $requests->filter(fn ($request): bool => $this->lists->isLate($request))->count(), 'critical'),
        ];
    }

    protected function records(User $user, string $search): Collection
    {
        return $this->waiting($user)->map(fn ($request): array => $this->requestRow($request))->values();
    }

    /**
     * @return Collection<int, MediaRequest>
     */
    private function waiting(User $user): Collection
    {
        return collect($this->lists->waitingOn($user))->flatMap(fn (Collection $group): array => $group->all())->unique('id')->sortBy('status_changed_at')->values();
    }
}
