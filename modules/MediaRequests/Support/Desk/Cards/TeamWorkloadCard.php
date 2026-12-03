<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk\Cards;

use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * The media team's workload: unclaimed and late requests as figures, and each
 * member with the requests they are working on. Only the team and the media
 * manager are offered it (the board's own rule).
 */
final class TeamWorkloadCard extends MediaCard
{
    public function key(): string
    {
        return 'workload';
    }

    public function route(): string
    {
        return 'media-requests.board';
    }

    public function allows(User $user): bool
    {
        return $user->can('viewTeam', MediaRequest::class);
    }

    public function icon(): string
    {
        return 'grid';
    }

    public function layout(): string
    {
        return 'meter';
    }

    public function figures(User $user): array
    {
        $working = $this->working();

        return [
            $this->figure((string) __('media_requests_desk.figures.to_claim'), MediaRequest::query()->where('status', Status::ToClaim->value)->count(), 'warn'),
            $this->figure((string) __('media_requests_desk.figures.in_work'), $working->count(), 'active'),
            $this->figure((string) __('media_requests_desk.figures.late'), $working->filter(fn (MediaRequest $request): bool => $this->lists->isLate($request))->count(), 'critical'),
        ];
    }

    protected function records(User $user, string $search): Collection
    {
        $working = $this->working()->groupBy('assignee_id');
        $largest = max(1, $working->map->count()->max() ?? 1);
        $rows = [];

        foreach (app(MediaTeam::class)->members() as $member) {
            $count = $working->get($member->employee_id)?->count() ?? 0;

            $rows[] = $this->shaped(
                $this->row('m'.$member->id, $member->name, trans_choice('media_requests_desk.cards.workload.requests', $count, ['count' => $count]), null, route('media-requests.board', ['assignee' => (string) $member->employee_id]), $member->name),
                bar: ['to' => $this->share($count, $largest), 'tone' => $count === 0 ? 'neutral' : 'active'],
            );
        }

        return collect($rows)->sortByDesc(fn (array $row): float => $row['bar']['to'] ?? 0)->values();
    }

    /**
     * Requests a team member is working on now (assigned, in progress).
     *
     * @return Collection<int, MediaRequest>
     */
    private function working(): Collection
    {
        return MediaRequest::query()
            ->whereIn('status', Status::values(Status::working()))
            ->whereNotNull('assignee_id')
            ->get(['id', 'assignee_id', 'status', 'planned_for', 'needed_by', 'status_changed_at']);
    }
}
