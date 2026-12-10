<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * What the request lists share: the board's columns, the groups of the
 * approvals page, who holds a request, and whether it runs late.
 */
final class MediaLists
{
    /**
     * Board columns, left to right.
     *
     * @var list<string>
     */
    public const array Columns = ['approval', 'claim', 'work', 'int', 'req', 'finish', 'done'];

    /**
     * The approvals page: group => [statuses to look at, policy ability that
     * decides whether the user may act]. Order is the page order.
     *
     * @var array<string, array{0: list<Status>, 1: string}>
     */
    public const array Groups = [
        'program' => [[Status::ProgramApproval], 'approveProgram'],
        'media' => [[Status::MediaApproval], 'approveMedia'],
        'check' => [[Status::InternalReview], 'reviewInternal'],
        'text' => [[Status::ToClaim, Status::Assigned, Status::InProgress, Status::TextReview], 'reviewText'],
        'publish' => [[Status::Publishing], 'publish'],
        'review' => [[Status::RequesterReview], 'reviewResult'],
        'reply' => [[Status::NeedsInfo], 'reply'],
        'resume' => [[Status::OnHold], 'resume'],
    ];

    public function __construct(private readonly MediaTeam $team) {}

    /**
     * The board column of a request, or null when it has none (closed without delivery).
     * A request waiting for an answer or on hold stays where it paused.
     */
    public function columnOf(MediaRequest $request): ?string
    {
        $status = in_array($request->status, [Status::NeedsInfo, Status::OnHold], true)
            ? ($request->return_to ?? Status::MediaApproval)
            : $request->status;

        return match ($status) {
            Status::ProgramApproval, Status::MediaApproval => 'approval',
            Status::ToClaim => 'claim',
            Status::Assigned, Status::InProgress => 'work',
            Status::InternalReview, Status::TextReview => 'int',
            Status::RequesterReview => 'req',
            Status::Production, Status::Delivery, Status::Publishing => 'finish',
            Status::Delivered => 'done',
            default => null,
        };
    }

    /**
     * Everything the user must act on now, by group; empty groups are left out.
     *
     * @return array<string, Collection<int, MediaRequest>>
     */
    public function waitingOn(User $user): array
    {
        $statuses = array_values(array_unique(array_map(
            fn (Status $status): string => $status->value,
            array_merge(...array_map(fn (array $group): array => $group[0], array_values(self::Groups))),
        )));

        $candidates = MediaRequest::query()
            ->with(['requester', 'assignee', 'program'])
            ->visibleTo($user)
            ->whereIn('status', $statuses)
            ->orderBy('needed_by')
            ->orderBy('id')
            ->get();

        $groups = [];

        foreach (self::Groups as $key => [$groupStatuses, $ability]) {
            $mine = $candidates
                ->filter(fn (MediaRequest $request): bool => in_array($request->status, $groupStatuses, true) && $user->can($ability, $request))
                ->values();

            if ($mine->isNotEmpty()) {
                $groups[$key] = $mine;
            }
        }

        return $groups;
    }

    /**
     * How many requests wait on the user (the approvals page's total).
     */
    public function waitingCount(User $user): int
    {
        return array_sum(array_map(fn (Collection $requests): int => $requests->count(), $this->waitingOn($user)));
    }

    /**
     * Whether the user can ever have something waiting: a manager, an
     * approver of a program, or a person who files requests.
     */
    public function canHaveItems(User $user): bool
    {
        return $this->team->canManage($user)
            || $this->team->approvedProgramIds($user) !== []
            || ($user->employee_id !== null && $user->can('media-requests.view-own'));
    }

    /**
     * Who holds the next move, by name, or null once closed.
     */
    public function holderName(MediaRequest $request): ?string
    {
        return match ($request->owner()) {
            'assignee' => $this->employeeName($request->assignee),
            'requester' => $this->employeeName($request->requester),
            'program_manager' => $this->team->programApprover($request->program)->name ?? (string) __('media_requests.owners.program_manager'),
            'media_manager', 'team', 'pr', 'publisher' => (string) __('media_requests.owners.'.$request->owner()),
            default => null,
        };
    }

    private function employeeName(?Model $employee): ?string
    {
        $name = $employee?->getAttribute('name');

        return is_string($name) ? $name : null;
    }

    /**
     * Late: work past its planned date, a check waiting more than the allowed
     * hours, or any other step waiting that long.
     */
    public function isLate(MediaRequest $request): bool
    {
        if (! $request->isOpen()) {
            return false;
        }

        if (in_array($request->status, Status::working(), true)) {
            $due = $request->planned_for ?? $request->needed_by;

            return $due !== null && $due->lt(today());
        }

        return $request->status_changed_at !== null
            && $request->status_changed_at->lt(now()->subHours((int) config('media-requests.late_after_hours', 24)));
    }

    /**
     * The x-ui.chip tone of a status.
     */
    public function chipTone(Status $status): string
    {
        return match ($status) {
            Status::Cancelled => 'neutral',
            default => ['wait' => 'neutral', 'work' => 'active', 'attn' => 'warn', 'done' => 'good', 'stop' => 'critical'][$status->tone()] ?? 'neutral',
        };
    }
}
