<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Notifications;

use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * Who hears about what, as the old media app told them: the person whose turn
 * it is, the requester so nothing at the end is a surprise, and the program
 * approver on what reaches the requester. `direct` is the person addressed
 * (a mute does not silence it); `copies` are the others kept informed.
 *
 * In the hub the old PR-reviewer and publisher fall to the media manager
 * (see MediaRequestPolicy). Employees without an account are left out.
 */
final class MediaRequestAudience
{
    public function __construct(private readonly MediaTeam $team) {}

    /**
     * @return array{direct: list<User>, copies: list<User>}
     */
    public function forStep(MediaRequest $request, string $step, ?int $actorEmployeeId = null): array
    {
        $requester = $this->requester($request);
        $approver = $this->approver($request);

        [$direct, $copies] = match ($step) {
            'submitted' => [
                [...$this->owners($request), ...($actorEmployeeId !== null && (int) $request->requester_id !== $actorEmployeeId ? $requester : [])],
                [],
            ],
            'pack_requested' => [$this->team->members()->all(), []],
            'edited', 'replied', 'resumed', 'nudged' => [$this->owners($request), []],
            'program_approved', 'assigned', 'text_approved' => [$this->owners($request), $requester],
            'media_approved' => [$this->owners($request), [...$requester, ...($request->isLinkedIn() ? $this->managers() : [])]],
            'result_sent' => $request->status === Status::RequesterReview
                ? [$requester, $approver]
                : [$this->owners($request), []],
            'internal_approved', 'delivered', 'published' => [$requester, $approver],
            'claimed', 'started', 'draft_shared', 'ready', 'info_requested', 'rejected', 'held' => [$requester, []],
            'returned_to_designer', 'changes_requested', 'result_approved' => [$this->assignee($request), []],
            'cancelled' => [$this->assignee($request), $this->managers()],
            'commented' => $this->conversation($request, $actorEmployeeId),
            default => [[], []],
        };

        return $this->distinct(array_values($direct), $copies);
    }

    /**
     * The people a scheduled reminder goes to: whoever holds the request; a
     * late one also the assignee and the media manager.
     *
     * @return list<User>
     */
    public function forReminder(MediaRequest $request, string $kind): array
    {
        $users = match ($kind) {
            'overdue' => [...$this->owners($request), ...$this->assignee($request), ...$this->managers()],
            default => $this->owners($request),
        };

        return $this->distinct($users, [])['direct'];
    }

    /**
     * Whoever holds the request now.
     *
     * @return list<User>
     */
    public function owners(MediaRequest $request): array
    {
        return match ($request->owner()) {
            'requester' => $this->requester($request),
            'program_manager' => $this->approver($request),
            'media_manager', 'pr', 'publisher' => $this->managers(),
            'team' => array_values($this->team->members()->all()),
            'assignee' => $this->assignee($request),
            default => [],
        };
    }

    /**
     * A message from the requester goes to whoever has the request, one from
     * the team to the requester and the assignee. The media manager and the
     * program approver are told of every message either way.
     *
     * @return array{0: list<User>, 1: list<User>}
     */
    private function conversation(MediaRequest $request, ?int $actorEmployeeId): array
    {
        $fromRequester = $actorEmployeeId !== null && $actorEmployeeId === (int) $request->requester_id;

        return [
            $fromRequester ? $this->assignee($request) : [...$this->requester($request), ...$this->assignee($request)],
            [...$this->managers(), ...$this->approver($request)],
        ];
    }

    /**
     * @return list<User>
     */
    private function requester(MediaRequest $request): array
    {
        return $this->accountOf($request->requester_id);
    }

    /**
     * @return list<User>
     */
    private function assignee(MediaRequest $request): array
    {
        return $this->accountOf($request->assignee_id);
    }

    /**
     * @return list<User>
     */
    private function approver(MediaRequest $request): array
    {
        $approver = $this->team->programApprover($request->loadMissing('program')->program);

        return $approver === null ? [] : [$approver];
    }

    /**
     * The media managers; when none has an account, whoever stands in for
     * them (the administrator roles), so a message still reaches someone.
     *
     * @return list<User>
     */
    private function managers(): array
    {
        $managers = $this->team->managers();

        return $managers->isNotEmpty()
            ? array_values($managers->all())
            : array_values(User::role((array) config('access-control.administrator_roles', []))->get()->all());
    }

    /**
     * @return list<User>
     */
    private function accountOf(?int $employeeId): array
    {
        $user = $this->team->userOf($employeeId);

        return $user === null ? [] : [$user];
    }

    /**
     * Each person once, direct before copy.
     *
     * @param  list<User>  $direct
     * @param  list<User>  $copies
     * @return array{direct: list<User>, copies: list<User>}
     */
    private function distinct(array $direct, array $copies): array
    {
        $direct = collect($direct)->unique('id')->values();
        $copies = collect($copies)->unique('id')->reject(fn (User $user): bool => $direct->contains('id', $user->id))->values();

        return ['direct' => array_values($direct->all()), 'copies' => array_values($copies->all())];
    }
}
