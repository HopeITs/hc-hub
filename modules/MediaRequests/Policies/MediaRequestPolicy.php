<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Policies;

use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * Who may do what to a media request, by status. One ability per workflow step;
 * the workflow calls these exact names.
 *
 * Checks read only hub permissions (media-requests.*) through the user and
 * MediaTeam, never role names. People columns hold HR employee ids, compared
 * with the account's employee_id. In the hub the old PR-reviewer and publisher
 * concepts fall to the media manager or the team, because the hub has no such
 * permission. Area coverage stays: see claim().
 */
final class MediaRequestPolicy
{
    private const array TextReviewStatuses = [Status::ToClaim, Status::Assigned, Status::InProgress, Status::TextReview];

    public function __construct(private readonly MediaTeam $team) {}

    /**
     * Whether the user may open the requests list.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('media-requests.view-own');
    }

    /**
     * The team's own pages (board, statistics): the media team and the media manager.
     */
    public function viewTeam(User $user): bool
    {
        return $this->team->isMember($user) || $this->team->canManage($user);
    }

    /**
     * Whether the user may file a request (needs an HR employee to be the requester).
     */
    public function create(User $user): bool
    {
        return $user->can('media-requests.create') && $user->employee_id !== null;
    }

    /**
     * The requester, the media manager, the team and the program approver.
     */
    public function view(User $user, MediaRequest $request): bool
    {
        return $this->isRequester($user, $request)
            || $this->team->canManage($user)
            || $this->team->isMember($user)
            || $this->isProgramApprover($user, $request);
    }

    /**
     * The requester edits their own non-pack request while it is still editable.
     */
    public function update(User $user, MediaRequest $request): bool
    {
        return $this->isRequester($user, $request)
            && ! $request->isPack()
            && in_array($request->status, Status::editable(), true);
    }

    /**
     * Anyone who can see an open request may discuss it.
     */
    public function comment(User $user, MediaRequest $request): bool
    {
        return $request->isOpen() && $this->view($user, $request);
    }

    /**
     * Files and links on an open request: requester, team, media manager.
     */
    public function attach(User $user, MediaRequest $request): bool
    {
        return $request->isOpen()
            && ($this->isRequester($user, $request) || $this->team->isMember($user) || $this->team->canManage($user));
    }

    /**
     * The program step: its approver (or the media manager standing in).
     */
    public function approveProgram(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::ProgramApproval && $this->isProgramApprover($user, $request);
    }

    /**
     * The media manager's approval.
     */
    public function approveMedia(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::MediaApproval && $this->team->canManage($user);
    }

    /**
     * Pick or change the assignee.
     */
    public function assign(User $user, MediaRequest $request): bool
    {
        return $this->team->canManage($user)
            && in_array($request->status, [Status::ToClaim, Status::Assigned, Status::InProgress], true);
    }

    /**
     * A team member takes an unclaimed request. A shoot is taken by the team
     * of the place; someone else goes only when the media manager sends them.
     */
    public function claim(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::ToClaim
            && $this->team->isMember($user)
            && $this->team->coversArea($user, $request);
    }

    /**
     * The assignee (or media manager) starts the work.
     */
    public function start(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::Assigned && $this->isDoer($user, $request);
    }

    /**
     * Work in progress: sharing a draft and sending the result.
     */
    public function work(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::InProgress && $this->isDoer($user, $request);
    }

    /**
     * The media manager's internal check of the result.
     */
    public function reviewInternal(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::InternalReview && $this->team->canManage($user);
    }

    /**
     * The requester (or program approver) judges the result.
     */
    public function reviewResult(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::RequesterReview
            && ($this->isRequester($user, $request) || $this->isProgramApprover($user, $request));
    }

    /**
     * Production (printing) is done.
     */
    public function markReady(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::Production && $this->isDoer($user, $request);
    }

    /**
     * Hand the result over; a pack is handed over by any team member.
     */
    public function deliver(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::Delivery
            && ($this->isDoer($user, $request) || ($request->isPack() && $this->team->isMember($user)));
    }

    /**
     * The LinkedIn text check, once the media side approved and until it is cleared.
     */
    public function reviewText(User $user, MediaRequest $request): bool
    {
        return $request->isLinkedIn()
            && $request->text_ok_at === null
            && $request->media_approved_at !== null
            && in_array($request->status, self::TextReviewStatuses, true)
            && $this->team->canManage($user);
    }

    /**
     * Post the LinkedIn item.
     */
    public function publish(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::Publishing && $this->team->canManage($user);
    }

    /**
     * Ask the requester for more information; who may depends on the step.
     */
    public function askInfo(User $user, MediaRequest $request): bool
    {
        return match ($request->status) {
            Status::ProgramApproval => $this->isProgramApprover($user, $request),
            Status::MediaApproval, Status::ToClaim => $this->team->canManage($user),
            Status::Assigned, Status::InProgress => $this->isDoer($user, $request),
            default => false,
        };
    }

    /**
     * The requester answers a question put to them.
     */
    public function reply(User $user, MediaRequest $request): bool
    {
        return $request->status === Status::NeedsInfo && $this->isRequester($user, $request);
    }

    /**
     * Decline at an approval step.
     */
    public function reject(User $user, MediaRequest $request): bool
    {
        return ($request->status === Status::ProgramApproval && $this->isProgramApprover($user, $request))
            || ($request->status === Status::MediaApproval && $this->team->canManage($user));
    }

    /**
     * Pause a request: the program side at its step, the media manager elsewhere.
     */
    public function hold(User $user, MediaRequest $request): bool
    {
        if ($request->status === Status::ProgramApproval) {
            return $this->isProgramApprover($user, $request);
        }

        return $this->team->canManage($user)
            && $request->isOpen()
            && ! in_array($request->status, [Status::OnHold, Status::NeedsInfo], true);
    }

    /**
     * Resume a paused request: only the side that paused it.
     */
    public function resume(User $user, MediaRequest $request): bool
    {
        if ($request->status !== Status::OnHold) {
            return false;
        }

        return $request->held_by === 'program_manager'
            ? $this->isProgramApprover($user, $request)
            : $this->team->canManage($user);
    }

    /**
     * Cancel an open request (not once it is being handed over).
     */
    public function cancel(User $user, MediaRequest $request): bool
    {
        return $request->isOpen()
            && $request->status !== Status::Delivery
            && ($this->isRequester($user, $request) || $this->team->canManage($user));
    }

    /**
     * Remind whoever holds the request, once it waited long enough and was not nudged lately.
     */
    public function nudge(User $user, MediaRequest $request): bool
    {
        if (! $request->isOpen() || $request->nudgedRecently()) {
            return false;
        }

        $waitedSince = $request->status_changed_at;

        if ($waitedSince !== null && $waitedSince->greaterThan(now()->subHours((int) config('media-requests.late_after_hours', 24)))) {
            return false;
        }

        $isRequester = $this->isRequester($user, $request);
        $isProgramApprover = $this->isProgramApprover($user, $request);
        $isManager = $this->team->canManage($user);

        $holdsIt = match ($request->owner()) {
            'requester' => $isRequester,
            'program_manager' => $isProgramApprover,
            'media_manager', 'pr', 'publisher' => $isManager,
            'assignee' => $this->isDoer($user, $request),
            default => false,
        };

        return ! $holdsIt && ($isRequester || $isProgramApprover || $isManager);
    }

    /**
     * Read the module's activity log.
     */
    public function viewLog(User $user): bool
    {
        return $user->can('media-requests.view-log');
    }

    /**
     * Export requests.
     */
    public function export(User $user): bool
    {
        return $user->can('media-requests.export');
    }

    /**
     * Soft delete a request.
     */
    public function delete(User $user, MediaRequest $request): bool
    {
        return $this->team->canManage($user);
    }

    /**
     * Bring a deleted request back.
     */
    public function restore(User $user, MediaRequest $request): bool
    {
        return $this->team->canManage($user);
    }

    private function isRequester(User $user, MediaRequest $request): bool
    {
        return $user->employee_id !== null && (int) $request->requester_id === (int) $user->employee_id;
    }

    private function isProgramApprover(User $user, MediaRequest $request): bool
    {
        return $this->team->approvesFor($user, $request->program_id) || $this->team->canManage($user);
    }

    private function isDoer(User $user, MediaRequest $request): bool
    {
        return ($user->employee_id !== null && $request->assignee_id !== null && (int) $request->assignee_id === (int) $user->employee_id)
            || $this->team->canManage($user);
    }
}
