<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models\Concerns;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * Query scopes behind the request lists (my requests, approvals, team board).
 * visibleTo() repeats MediaRequestPolicy::view as a query: change both together.
 */
trait FiltersRequestLists
{
    /**
     * Only what the user may open: the media team and manager see everything,
     * a program approver the requests of their programs, anyone else their own.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $team = app(MediaTeam::class);

        if ($team->canManage($user) || $team->isMember($user)) {
            return;
        }

        $programIds = $team->approvedProgramIds($user);

        $query->where(function (Builder $visible) use ($user, $programIds): void {
            $visible->whereRaw('1 = 0');

            if ($user->employee_id !== null) {
                $visible->orWhere('requester_id', $user->employee_id);
            }

            if ($programIds !== []) {
                $visible->orWhereIn('program_id', $programIds);
            }
        });
    }

    /**
     * The requests a person is part of: asked by them, assigned to them, or
     * for a program they approve. Always inside what they may open.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function involving(Builder $query, User $user): void
    {
        $programIds = app(MediaTeam::class)->approvedProgramIds($user);

        $query->where(function (Builder $involved) use ($user, $programIds): void {
            $involved->whereRaw('1 = 0');

            if ($user->employee_id !== null) {
                $involved->orWhere('requester_id', $user->employee_id)->orWhere('assignee_id', $user->employee_id);
            }

            if ($programIds !== []) {
                $involved->orWhereIn('program_id', $programIds);
            }
        });
    }

    /**
     * What the team board shows: everything open, and what was delivered lately.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function onBoard(Builder $query, int $deliveredDays = 30): void
    {
        $query->where(function (Builder $board) use ($deliveredDays): void {
            $board->whereIn('status', Status::values(Status::open()))
                ->orWhere(fn (Builder $done) => $done->where('status', Status::Delivered->value)
                    ->where('delivered_at', '>=', now()->subDays($deliveredDays)));
        });
    }

    /**
     * A free-text search on the reference and the name.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $term): void
    {
        $term = trim($term);

        if ($term === '') {
            return;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $query->where(fn (Builder $words) => $words->where('reference', 'like', $like)->orWhere('title', 'like', $like));
    }

    /**
     * A status filter: "open", "closed" (rejected or cancelled), or one status.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inStage(Builder $query, string $stage): void
    {
        match (true) {
            $stage === 'open' => $query->whereIn('status', Status::values(Status::open())),
            $stage === 'closed' => $query->whereIn('status', Status::values([Status::Rejected, Status::Cancelled])),
            Status::tryFrom($stage) !== null => $query->where('status', $stage),
            default => null,
        };
    }
}
