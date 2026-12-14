<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Leave;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\RecipientFilter;
use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Support\Journeys\DeliveryLedger;
use Throwable;

/**
 * Who hears about a leave request, and the hub notifications they get (the
 * old NewLeaveRequest, ActionLeaveRequest, HRSawLeaveRequest,
 * LeaveRequestObjected and ActionLeaveBalance). Each sentence lives in
 * hr_leave.notifications and links to the request's own page.
 *
 *  - a new request: the direct managers and the HR of the requester's city;
 *  - a decision: the requester, then that city's HR;
 *  - "seen by HR": the requester, then the managers;
 *  - an objection: the managers (to decide again), then the requester;
 *  - a balance change: the requester and the direct managers.
 *
 * The actor never notifies themself. A failed send is reported, never thrown:
 * it must not undo the write it describes.
 *
 * Every send passes RecipientFilter (hub decision D7), so a user who muted
 * the `leaves` module is skipped. As everywhere in the hub, a mute only hides
 * team-wide notices: what is addressed to the person stays (their own request
 * or balance, and a request waiting on their decision as direct manager).
 */
class LeaveNotificationService
{
    public const string MODULE = 'leaves';

    public function __construct(private readonly RecipientFilter $filter) {}

    public function sendNewRequest(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $audience = $this->newRequestAudience($leaveRequest, $actor);

        $this->send($audience['managers'], $leaveRequest, 'new_request', $actor, NotificationPriority::Important, directIds: $this->ids($audience['managers']), copiesToLeaveCover: true);
        $this->send($audience['hr']->reject(fn (User $user): bool => $audience['managers']->contains('id', $user->id))->values(), $leaveRequest, 'new_request', $actor, NotificationPriority::Important);
    }

    /**
     * Who is told about a new request, split by group. sendNewRequest() sends
     * to exactly these accounts, and LeaveRequestNextStep reads the same lists,
     * so the "who acts next" text can never drift from who was notified.
     *
     * @return array{managers: Collection<int, User>, hr: Collection<int, User>}
     */
    public function newRequestAudience(LeaveRequest $leaveRequest, ?User $actor = null): array
    {
        $leaveRequest = $this->loadContext($leaveRequest);

        return [
            'managers' => $this->unique($this->managerRecipients($leaveRequest), [$actor?->id]),
            'hr' => $this->unique($this->hrRecipients($leaveRequest), [$actor?->id]),
        ];
    }

    public function sendDecision(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);

        if ($leaveRequest->awaitsHrApproval()) {
            $this->sendAwaitsHr($leaveRequest, $actor);

            return;
        }

        $accepted = (int) $leaveRequest->status === LeaveRequestStatus::Accepted->value;
        $employees = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id]);

        $this->send($employees, $leaveRequest, $accepted ? 'accepted_you' : 'rejected_you', $actor, NotificationPriority::Important, directIds: $this->ids($employees));
        $this->send(
            $this->unique($this->hrRecipients($leaveRequest), [$actor?->id, ...$employees->pluck('id')->all()]),
            $leaveRequest,
            $accepted ? 'accepted' : 'rejected',
            $actor,
            NotificationPriority::Info,
        );

        $this->sendCoverNamed($leaveRequest, $actor);
    }

    /** The reasons a named alternative no longer covers an accepted leave. */
    public const string RELEASED_CANCELLED = 'cancelled';

    public const string RELEASED_REOPENED = 'reopened';

    public const string RELEASED_REPLACED = 'replaced';

    /**
     * The alternative of an accepted leave is told they cover it (hc-hr,
     * decided 2026-12-02). Once per leave and person, whichever path names
     * them; a release gives the claim back, so being named again tells again.
     */
    public function sendCoverNamed(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        if ((int) $leaveRequest->status !== LeaveRequestStatus::Accepted->value) {
            return;
        }

        $leaveRequest = $this->loadContext($leaveRequest);
        $ledger = app(DeliveryLedger::class);

        foreach ($this->alternativeRecipients($leaveRequest, [$actor?->id]) as $user) {
            if ($ledger->claim('leave-cover-named', (int) $user->id, [(int) $leaveRequest->id], $leaveRequest->start_at) === []) {
                continue;
            }

            $this->sendToCover(collect([$user]), $leaveRequest, 'cover_named', $actor);
        }
    }

    /**
     * The alternative of a leave that WAS accepted no longer covers it:
     * cancelled, sent back to the manager by HR, or another colleague named.
     * Callers send it only for a request that had been accepted.
     *
     * @param  self::RELEASED_*  $reason
     */
    public function sendAlternativeReleased(LeaveRequest $leaveRequest, string $reason, ?User $actor = null, ?int $alternativeId = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $recipients = $this->alternativeRecipients($leaveRequest, [$actor?->id], $alternativeId);

        $this->sendToCover($recipients, $leaveRequest, 'cover_released_'.$reason, $actor);

        $ledger = app(DeliveryLedger::class);

        foreach ($recipients as $user) {
            $ledger->release('leave-cover-named', (int) $user->id, [(int) $leaveRequest->id], $leaveRequest->start_at);
        }
    }

    /**
     * An accepted leave was edited. Its alternative was told on acceptance,
     * so: a replaced one hears they no longer cover it, a newly named one is
     * told as on acceptance, and one who stays is told the new period when it
     * moved. Nothing for a content-only edit.
     */
    public function sendAcceptedLeaveEdited(LeaveRequest $leaveRequest, ?int $fromId, bool $periodChanged, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $toId = $leaveRequest->alternative_employee_id === null ? null : (int) $leaveRequest->alternative_employee_id;

        if ($fromId !== $toId) {
            if ($fromId !== null) {
                $this->sendAlternativeReleased($leaveRequest, self::RELEASED_REPLACED, $actor, $fromId);
            }

            $this->sendCoverNamed($leaveRequest, $actor);

            return;
        }

        if ($periodChanged) {
            $this->sendToCover($this->alternativeRecipients($leaveRequest, [$actor?->id]), $leaveRequest, 'cover_moved', $actor);
        }
    }

    /**
     * An accepted leave was cancelled before it started (HR-027): the employee
     * (unless they cancelled it), the direct managers, and the city's HR unless
     * the actor is one of them.
     */
    public function sendCancellation(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $employee = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id]);
        $requesterId = $this->requesterAccount($leaveRequest)?->id;
        $managers = $this->unique($this->managerRecipients($leaveRequest), [$actor?->id, $requesterId]);
        $hr = $this->hrRecipients($leaveRequest);
        $hr = $actor !== null && $hr->contains('id', $actor->id)
            ? collect()
            : $this->unique($hr, [$requesterId, ...$managers->pluck('id')->all()]);
        $date = ['date' => ['date' => $leaveRequest->start_at?->toDateString()]];

        $this->send($employee, $leaveRequest, 'cancelled_you', $actor, NotificationPriority::Important, $date, $this->ids($employee));
        $this->send($managers->merge($hr), $leaveRequest, 'cancelled', $actor, NotificationPriority::Info, $date, $this->ids($managers));
        $this->sendAlternativeReleased($leaveRequest, self::RELEASED_CANCELLED, $actor);
    }

    /**
     * The direct manager approved an exceptional December leave (T1): the
     * requester hears it now waits for HR, and the city's HR is asked to
     * approve or reject it.
     */
    public function sendAwaitsHr(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $employee = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id]);
        $hr = $this->unique($this->hrRecipients($leaveRequest), [$actor?->id, ...$employee->pluck('id')->all()]);

        $this->send($employee, $leaveRequest, 'awaits_hr_you', $actor, NotificationPriority::Info, directIds: $this->ids($employee));
        $this->send($hr, $leaveRequest, 'awaits_hr', $actor, NotificationPriority::Important, directIds: $this->ids($hr));
    }

    public function sendHrReview(LeaveRequest $leaveRequest, ?User $actor = null): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $employees = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id]);

        $this->send($employees, $leaveRequest, 'seen_you', $actor, NotificationPriority::Info, directIds: $this->ids($employees));
        $this->send(
            $this->unique($this->managerRecipients($leaveRequest), [$actor?->id, ...$employees->pluck('id')->all()]),
            $leaveRequest,
            'seen',
            $actor,
            NotificationPriority::Info,
        );
    }

    /**
     * HR objected (C3 G3): the direct manager is asked to decide again and the
     * requester is told why the request is pending once more.
     */
    public function sendObjection(LeaveRequest $leaveRequest, ?User $actor, string $note): void
    {
        $leaveRequest = $this->loadContext($leaveRequest);
        $managers = $this->unique($this->managerRecipients($leaveRequest), [$actor?->id]);

        $requester = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id, ...$managers->pluck('id')->all()]);

        $this->send($managers, $leaveRequest, 'objected', $actor, NotificationPriority::Important, ['note' => $note], $this->ids($managers));
        $this->send($requester, $leaveRequest, 'objected_you', $actor, NotificationPriority::Important, ['note' => $note], $this->ids($requester));
    }

    /**
     * HR added to or took from an annual balance (the old ActionLeaveBalance).
     */
    public function sendBalanceChange(LeaveBalance $balance, ?User $actor, string $operation, string $amount, ?string $note): void
    {
        $contract = Contract::query()
            ->with([
                'employee:id,first_name_en,first_name_ar,last_name_en,last_name_ar',
                'employee.account:id,employee_id,locale',
                'position:id,direct_manager_id',
                'position.directManager:id',
                'position.directManager.activeContracts:id,position_id,employee_id',
                'position.directManager.activeContracts.employee:id,is_active',
                'position.directManager.activeContracts.employee.account:id,employee_id,locale',
            ])
            ->find($balance->contract_id);

        if ($contract === null) {
            return;
        }

        $params = [
            'employee' => $this->localizedName($contract->employee),
            'amount' => $amount,
            'note' => (string) $note,
        ];
        $key = $operation === 'sum' ? 'balance_added' : 'balance_taken';
        $requester = $contract->employee?->account;
        $managers = collect($contract->position?->directManager->activeContracts ?? [])
            ->map(fn (Contract $held) => $held->employee?->is_active ? $held->employee->account : null);

        $own = $this->unique(collect([$requester]), [$actor?->id]);

        $this->dispatch($own, $key.'_you', $params, $actor, ['route' => 'hr.leave.index'], directIds: $this->ids($own));
        $this->dispatch($this->unique($managers, [$actor?->id, $requester?->id]), $key, $params, $actor, ['route' => 'hr.leave.team']);
    }

    /**
     * The decider named another alternative when accepting: the requester is
     * told who was replaced and by whom. Nothing when nothing changed.
     */
    public function sendAlternativeChanged(LeaveRequest $leaveRequest, ?int $fromId, ?int $toId, ?User $actor = null): void
    {
        if ($fromId === $toId) {
            return;
        }

        $leaveRequest = $this->loadContext($leaveRequest);
        $names = Employee::query()->whereKey(array_filter([$fromId, $toId]))->get()->keyBy('id');
        $requester = $this->unique(collect([$this->requesterAccount($leaveRequest)]), [$actor?->id]);

        $nameOf = fn (?int $id): array => ['localized' => [
            'en' => $id === null ? __('hr_leave.alternative.none', [], 'en') : (string) $names->get($id)?->nameForLocale('en'),
            'ar' => $id === null ? __('hr_leave.alternative.none', [], 'ar') : (string) $names->get($id)?->nameForLocale('ar'),
        ]];

        $type = $leaveRequest->leaveBalance?->leaveType;
        $params = [
            'type' => ['localized' => ['en' => (string) $type?->name_en, 'ar' => (string) $type?->name_ar]],
            'previous' => $nameOf($fromId),
            'current' => $nameOf($toId),
        ];

        $this->dispatch($requester, 'alternative_changed', $params, $actor, ['route' => 'hr.leave.show', 'parameters' => ['leaveRequest' => $leaveRequest->id]], NotificationPriority::Info, $this->ids($requester));
        $this->sendCoverNamed($leaveRequest, $actor);
    }

    private function loadContext(LeaveRequest $leaveRequest): LeaveRequest
    {
        return $leaveRequest->loadMissing([
            'leaveBalance.leaveType:id,name_en,name_ar',
            'leaveBalance.contract.employee.account',
            'leaveBalance.contract.employee.city',
            'leaveBalance.contract.position.directManager.activeContracts.employee.account',
        ]);
    }

    private function requesterAccount(LeaveRequest $leaveRequest): ?User
    {
        return $leaveRequest->leaveBalance?->contract?->employee?->account;
    }

    /**
     * Every active employee holding the direct-manager position (the
     * technical manager no longer exists, C3 G2).
     *
     * @return Collection<int, User|null>
     */
    private function managerRecipients(LeaveRequest $leaveRequest): Collection
    {
        $position = $leaveRequest->leaveBalance?->contract?->position;

        return collect($position?->directManager->activeContracts ?? [])
            ->map(fn (Contract $contract) => $contract->employee)
            ->filter(fn (?Employee $employee) => $employee?->is_active && $employee->account !== null)
            ->map(fn (Employee $employee) => $employee->account)
            ->values();
    }

    /**
     * Every account holding an HR role of the requester's governorate (HR-ALP,
     * or the regional role that covers it through access-control.hr_role_cities).
     *
     * @return Collection<int, User>
     */
    private function hrRecipients(LeaveRequest $leaveRequest): Collection
    {
        $slug = strtoupper(trim((string) $leaveRequest->leaveBalance?->contract?->employee?->city?->slug));

        if ($slug === '') {
            return collect();
        }

        $roles = collect((array) config('access-control.hr_role_cities', []))
            ->filter(fn (mixed $slugs) => is_array($slugs) && in_array($slug, $slugs, true))
            ->keys()
            ->map(fn (mixed $name): string => (string) $name)
            ->all();

        if ($roles === []) {
            $roles = ['HR-'.$slug];
        }

        return User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $roles))
            ->whereHas('employee', fn ($query) => $query->where('is_active', true))
            ->get(['id', 'employee_id', 'locale']);
    }

    /**
     * @template TUser of User|null
     *
     * @param  Collection<int, TUser>  $users
     * @param  array<int, int|null>  $excludedIds
     * @return Collection<int, User>
     */
    private function unique(Collection $users, array $excludedIds = []): Collection
    {
        $excludedIds = array_values(array_filter($excludedIds, fn ($id) => $id !== null));

        return $users
            ->filter(fn ($user) => $user instanceof User)
            ->reject(fn (User $user) => in_array($user->id, $excludedIds, true))
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<int>
     */
    private function ids(Collection $users): array
    {
        return array_values($users->map(fn (User $user): int => (int) $user->id)->all());
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  array<string, mixed>  $extra
     * @param  list<int>  $directIds  recipients this event is addressed to; a mute never drops them
     */
    private function send(Collection $recipients, LeaveRequest $leaveRequest, string $event, ?User $actor, NotificationPriority $priority, array $extra = [], array $directIds = [], bool $copiesToLeaveCover = false): void
    {
        $type = $leaveRequest->leaveBalance?->leaveType;
        $params = [
            'employee' => $this->localizedName($leaveRequest->leaveBalance?->contract?->employee),
            'type' => ['localized' => ['en' => (string) $type?->name_en, 'ar' => (string) $type?->name_ar]],
            'reason' => (string) $leaveRequest->reject_reason,
        ] + $extra;

        $this->dispatch($recipients, $event, $params, $actor, ['route' => 'hr.leave.show', 'parameters' => ['leaveRequest' => $leaveRequest->id]], $priority, $directIds, $copiesToLeaveCover);
    }

    /**
     * A notice to the named alternative. No link: they may not open the
     * request, and they decide nothing (hc-hr, decided 2026-12-02).
     *
     * @param  Collection<int, User>  $recipients
     */
    private function sendToCover(Collection $recipients, LeaveRequest $leaveRequest, string $event, ?User $actor): void
    {
        $employee = $leaveRequest->leaveBalance?->contract?->employee;
        $params = [
            'employee' => $this->localizedName($employee),
            'period' => ['localized' => ['en' => $this->period($leaveRequest, 'en'), 'ar' => $this->period($leaveRequest, 'ar')]],
        ];

        $this->dispatch($recipients, $event, $params, $actor, [], NotificationPriority::Info, $this->ids($recipients));
    }

    /**
     * The alternative's account, read by id rather than through a loaded
     * relation: the decision may just have named someone else.
     *
     * @param  array<int, int|null>  $excludedIds
     * @return Collection<int, User>
     */
    private function alternativeRecipients(LeaveRequest $leaveRequest, array $excludedIds = [], ?int $alternativeId = null): Collection
    {
        $alternativeId ??= $leaveRequest->alternative_employee_id === null ? null : (int) $leaveRequest->alternative_employee_id;
        $alternative = $alternativeId === null ? null : Employee::query()->with('account')->find($alternativeId);

        if ($alternative === null || ! $alternative->is_active) {
            return collect();
        }

        return $this->unique(collect([$alternative->account]), $excludedIds);
    }

    private function period(LeaveRequest $leaveRequest, string $locale): string
    {
        $start = $leaveRequest->start_at;
        $end = $leaveRequest->end_at ?? $start;

        if ($start === null) {
            return '';
        }

        if ($leaveRequest->type === 'hour') {
            return __('hr_leave.cover_period.hours', ['date' => $start->format('Y-m-d'), 'from' => $start->format('H:i'), 'to' => $end->format('H:i')], $locale);
        }

        if ($start->isSameDay($end)) {
            return __('hr_leave.cover_period.day', ['date' => $start->format('Y-m-d')], $locale);
        }

        return __('hr_leave.cover_period.days', ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')], $locale);
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  array<string, mixed>  $params
     * @param  array{route?: string, parameters?: array<string, mixed>}  $link
     * @param  list<int>  $directIds
     */
    private function dispatch(Collection $recipients, string $event, array $params, ?User $actor, array $link, NotificationPriority $priority = NotificationPriority::Info, array $directIds = [], bool $copiesToLeaveCover = false): void
    {
        $kept = $this->filter->apply($this->ids($recipients), self::MODULE, $actor?->id, $directIds);
        $recipients = $recipients->filter(fn (User $user): bool => in_array((int) $user->id, $kept, true))->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $payload = new NotificationPayload(
            kind: NotificationKind::Action,
            module: self::MODULE,
            priority: $priority,
            key: 'hr_leave.notifications.'.$event,
            params: $params,
            subjectType: null,
            subjectId: null,
            actorId: $actor?->id,
            link: $link,
            copiesToLeaveCover: $copiesToLeaveCover,
        );

        foreach ($recipients as $recipient) {
            try {
                $recipient->notify(new AppNotification($payload));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return array{localized: array{en: string, ar: string}}
     */
    private function localizedName(?Employee $employee): array
    {
        return ['localized' => [
            'en' => $employee?->nameForLocale('en') ?? '',
            'ar' => $employee?->nameForLocale('ar') ?? '',
        ]];
    }
}
