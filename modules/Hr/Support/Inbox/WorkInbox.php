<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Inbox;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\OffboardingJourney;
use Modules\Hr\Models\OnboardingJourney;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Models\ProbationReview;
use Modules\Hr\Models\ProfileChangeRequest;
use Modules\Hr\Models\RenewalJourney;
use Modules\Hr\Support\Contracts\ProbationReviews;
use Modules\Hr\Support\Desk\HrViewer;
use Modules\Hr\Support\Journeys\OnboardingDeliveries;
use Modules\Hr\Support\Journeys\OnboardingJourneys;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;
use WeakMap;

/**
 * The HR work inbox: everything waiting on one person, read from the records
 * themselves (nothing is stored for the inbox).
 *
 * Sources, as in the old HR app:
 *  - leave requests to decide: a pending request of someone who reports to
 *    one of the viewer's positions, or (HR with leaves.decide) of anyone in
 *    the viewer's governorates;
 *  - leave requests to review: HR with leaves.review sees decided requests
 *    HR has not confirmed yet, except the ones they decided themselves and
 *    their own requests;
 *  - checklist items to deliver or to take back (the viewer is named on them);
 *  - returned items to close and profile changes to approve (HR with
 *    employees.update, in their governorates);
 *  - open onboarding, renewal and exit journeys (same HR rule).
 *
 * A former employee's pending leave is nobody's work and is left out. Each
 * row opens the page that owns the record; the decision itself is made there.
 */
final class WorkInbox
{
    /**
     * The most rows read from one source.
     */
    public const int PerSource = 100;

    /**
     * How soon a leave must start to be urgent.
     */
    public const int UrgentDays = 2;

    /**
     * How long a decided leave may wait for HR's review before it is flagged (T3).
     */
    public const int StaleReviewDays = 14;

    /**
     * @var WeakMap<User, array{rows: Collection<int, array<string, mixed>>, counts: array<string, int>}>|null
     */
    private static ?WeakMap $snapshots = null;

    /**
     * The viewer's inbox, read once per request.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, counts: array{all: int, decide: int, review: int, checklist: int, profile: int, journey: int}}
     */
    public function for(User $user): array
    {
        self::$snapshots ??= new WeakMap;

        return self::$snapshots[$user] ??= $this->snapshot($user);
    }

    public function count(User $user): int
    {
        return $this->for($user)['counts']['all'];
    }

    /**
     * Whether anything can ever reach this person's inbox.
     */
    public function hasSources(User $user): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        $viewer = HrViewer::for($user);

        return $user->canAny(['leaves.decide', 'leaves.review', 'checklists.receive'])
            || $user->can('deliver', Checklist::class)
            || ($this->isHr($viewer) && $user->can('employees.update'))
            || $viewer->reportIds() !== [];
    }

    /**
     * @return array{rows: Collection<int, array<string, mixed>>, counts: array{all: int, decide: int, review: int, checklist: int, profile: int, journey: int}}
     */
    private function snapshot(User $user): array
    {
        $viewer = HrViewer::for($user);
        $decide = $this->leaveDecisions($user, $viewer);
        $review = $this->leaveReviews($user, $viewer);
        $checklist = $this->checklistItems($user, $viewer);
        $profile = $this->profileChanges($user, $viewer);
        // A trial's last-third review waits on the direct manager, not on HR: listed with the journeys.
        $journey = $this->journeys($user, $viewer)->merge($this->probationRequests($user))->merge($this->onboardingOwnerRows($user));

        return [
            'rows' => collect()->merge($decide)->merge($review)->merge($checklist)->merge($profile)->merge($journey)
                ->sortBy(fn (array $row): int => $row['since']?->getTimestamp() ?? PHP_INT_MAX)
                ->values(),
            'counts' => [
                'all' => $decide->count() + $review->count() + $checklist->count() + $profile->count() + $journey->count(),
                'decide' => $decide->count(),
                'review' => $review->count(),
                'checklist' => $checklist->count(),
                'profile' => $profile->count(),
                'journey' => $journey->count(),
            ],
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function leaveDecisions(User $user, HrViewer $viewer): Collection
    {
        $reports = $viewer->reportIds();
        $asHr = $this->isHr($viewer) && $user->can('leaves.decide');

        if ($reports === [] && ! $asHr) {
            return new Collection;
        }

        $cities = $viewer->cityScope();

        return $this->leaveQuery()
            ->where('status', LeaveRequestStatus::Pending->value)
            // T1: once the manager approved an exceptional request, only HR finishes it.
            ->when(! $asHr, fn (Builder $query) => $query->whereNull('manager_approved_at'))
            ->whereHas('leaveBalance.contract.employee', function (Builder $employee) use ($reports, $asHr, $cities, $viewer): void {
                $employee->where('is_active', true)
                    ->where('employees.id', '!=', (int) $viewer->employeeId())
                    ->where(function (Builder $reach) use ($reports, $asHr, $cities): void {
                        $reach->whereIn('employees.id', $reports);

                        if ($asHr) {
                            $reach->orWhere(fn (Builder $inCity) => $cities === null ? $inCity->whereRaw('1 = 1') : $inCity->whereIn('city_id', $cities));
                        }
                    });
            })
            ->orderByDesc('is_exceptional')
            ->orderBy('created_at')
            ->get()
            ->map(fn (LeaveRequest $leave): array => $this->leaveRow($leave, 'decide'));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function leaveReviews(User $user, HrViewer $viewer): Collection
    {
        if (! $this->isHr($viewer) || ! $user->can('leaves.review')) {
            return new Collection;
        }

        $cities = $viewer->cityScope();
        $self = $viewer->employeeId();

        return $this->leaveQuery()
            ->whereIn('status', [LeaveRequestStatus::Accepted->value, LeaveRequestStatus::Rejected->value])
            ->where('hr_approved', false)
            ->when($self !== null, fn (Builder $query) => $query->where(fn (Builder $by) => $by->whereNull('approved_by')->orWhere('approved_by', '!=', $self)))
            ->when($self !== null, fn (Builder $query) => $query->whereDoesntHave('leaveBalance.contract', fn (Builder $contract) => $contract->where('employee_id', $self)))
            ->whereHas('leaveBalance.contract.employee', fn (Builder $employee) => $employee->where('is_active', true)->when($cities !== null, fn (Builder $inCity) => $inCity->whereIn('city_id', $cities)))
            ->orderByDesc('is_exceptional')
            ->orderByRaw('COALESCE(approved_at, updated_at)')
            ->orderBy('id')
            ->get()
            ->map(fn (LeaveRequest $leave): array => $this->leaveRow($leave, 'review'));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function checklistItems(User $user, HrViewer $viewer): Collection
    {
        $self = $viewer->employeeId();
        $rows = new Collection;
        $query = fn (): Builder => Checklist::query()
            ->select(['id', 'item_id', 'employee_id', 'delivered_id', 'receiver_id', 'delivered_status', 'returned_status', 'returned_at', 'created_at', 'updated_at'])
            ->whereHas('employee')
            ->with(['item:id,name', 'employee:'.implode(',', [...Employee::NameColumns, 'city_id', 'is_active', 'username'])])
            ->orderBy('created_at')
            ->limit(self::PerSource);

        if ($self !== null && $user->can('deliver', Checklist::class)) {
            $rows = $rows->merge($query()->where('delivered_id', $self)->where('delivered_status', 'pending')->get()
                ->map(fn (Checklist $item): array => $this->checklistRow($item, 'deliver', $item->created_at)));
        }

        if ($self !== null && $user->can('checklists.receive')) {
            $rows = $rows->merge($query()->where('receiver_id', $self)->where('returned_status', 'pending')->get()
                ->map(fn (Checklist $item): array => $this->checklistRow($item, 'receive', $item->returned_at ?? $item->updated_at)));
        }

        if ($this->isHr($viewer) && $user->can('employees.update')) {
            $cities = $viewer->cityScope();
            $rows = $rows->merge($query()->where('returned_status', 'received')
                ->whereHas('employee', fn (Builder $employee) => $employee->when($cities !== null, fn (Builder $inCity) => $inCity->whereIn('city_id', $cities)))
                ->get()
                ->map(fn (Checklist $item): array => $this->checklistRow($item, 'finalize', $item->returned_at ?? $item->updated_at)));
        }

        return $rows;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function profileChanges(User $user, HrViewer $viewer): Collection
    {
        if (! $this->isHr($viewer) || ! $user->can('employees.update')) {
            return new Collection;
        }

        $cities = $viewer->cityScope();

        return ProfileChangeRequest::query()->pending()
            ->select(['id', 'employee_id', 'section', 'status', 'created_at'])
            ->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true)->when($cities !== null, fn (Builder $inCity) => $inCity->whereIn('city_id', $cities)))
            ->with('employee:'.implode(',', [...Employee::NameColumns, 'city_id', 'username']))
            ->orderBy('created_at')
            ->limit(self::PerSource)
            ->get()
            ->map(fn (ProfileChangeRequest $change): array => $this->row(
                "profile:{$change->id}:approve", 'profile', 'approve', $change->employee,
                (string) __('hr_communications.inbox.profile_section', ['section' => (string) $change->section]),
                $change->created_at, false, $this->profileLink($change->employee),
            ));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function journeys(User $user, HrViewer $viewer): Collection
    {
        if (! $this->isHr($viewer) || ! $user->can('employees.update')) {
            return new Collection;
        }

        $cities = $viewer->cityScope();
        $inReach = fn (Builder $employee) => $employee->when($cities !== null, fn (Builder $inCity) => $inCity->whereIn('city_id', $cities));
        $person = 'employee:'.implode(',', [...Employee::NameColumns, 'city_id', 'username']);
        $rows = new Collection;

        foreach ([
            'onboarding' => OnboardingJourney::query()->select(['id', 'employee_id', 'started_at', 'orientation_due_on', 'completed_at'])->whereNull('completed_at'),
            'renewal' => RenewalJourney::query()->select(['id', 'employee_id', 'started_at', 'decision', 'completed_at'])->whereNull('completed_at'),
            'exit' => OffboardingJourney::query()->select(['id', 'employee_id', 'started_at', 'completed_at'])->whereNull('completed_at'),
        ] as $kind => $query) {
            $rows = $rows->merge($query->whereHas('employee', $inReach)->with($person)->orderBy('started_at')->limit(self::PerSource)->get()
                ->map(fn ($journey): array => $this->row(
                    "journey:{$kind}:{$journey->id}", 'journey', $kind, $journey->employee,
                    (string) __('hr_communications.inbox.journey.'.$kind),
                    $journey->started_at, false, $this->profileLink($journey->employee),
                )));
        }

        return $rows;
    }

    /**
     * Trial reviews the user must answer as the direct manager of the trial's
     * position (ProbationReviews::pendingFor; HR standing in is notified, not
     * listed). The row opens the review page, which re-authorizes.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function probationRequests(User $user): Collection
    {
        if ($user->employee_id === null) {
            return new Collection;
        }

        return app(ProbationReviews::class)->pendingFor($user)
            ->with('employee:'.implode(',', [...Employee::NameColumns, 'city_id']))
            ->orderBy('started_at')
            ->limit(self::PerSource)
            ->get()
            ->filter(fn (ProbationReview $review): bool => $review->employee !== null && Gate::forUser($user)->allows('decide', $review))
            ->map(fn (ProbationReview $review): array => $this->row(
                "probation:{$review->id}:journey", 'journey', 'probation', $review->employee,
                (string) __('hr_communications.inbox.journey.probation'),
                $review->started_at, false, $this->link('hr.probation.show', ['review' => $review->id]),
            ))
            ->values();
    }

    /**
     * Onboarding work that waits on people other than HR: the direct manager's
     * orientation session with a new volunteer (the row opens the manager's
     * own page, which re-authorizes), the deliverer's items (electronics and
     * "other" items of a journey still open, the Mug once the trial is over),
     * and the volunteer's own policies and guideline. A row lists, it never
     * decides; a step past its deadline carries the urgent flag.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function onboardingOwnerRows(User $user): Collection
    {
        if ($user->employee_id === null) {
            return new Collection;
        }

        $deliveries = app(OnboardingDeliveries::class);
        $today = now(config('app.timezone'))->startOfDay();
        $person = 'employee:'.implode(',', [...Employee::NameColumns, 'city_id']);
        $row = fn (OnboardingJourney $journey, string $step, bool $late, string $href): array => $this->row(
            "onboarding-{$step}:{$journey->id}:journey", 'journey', 'onboarding_step', $journey->employee,
            (string) __('hr_onboarding.inbox.'.$step), $journey->started_at, $late, $href,
        );
        $rows = new Collection;

        // The direct manager's own session.
        OnboardingJourney::query()
            ->whereNull('completed_at')
            ->whereNull('manager_orientation_completed_at')
            ->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true))
            ->whereHas('contract.position.directManager.contracts', fn (Builder $running) => $running->activeNow()->where('employee_id', (int) $user->employee_id))
            ->with([$person, 'contract:id,start_date'])
            ->orderBy('orientation_due_on')
            ->limit(self::PerSource)
            ->get()
            ->each(fn (OnboardingJourney $journey) => $rows->push($row(
                $journey,
                $journey->manager_orientation_scheduled_for === null ? 'manager_schedule' : 'manager_record',
                $journey->managerOrientationIsLate(),
                $this->link('hr.onboarding.manager-session', ['employee' => $journey->employee_id]),
            )));

        // The deliverer: the cities the delivery list names them for, and their own city when they are IT.
        $cityIds = DefaultDeliverable::query()->where('employee_id', $user->employee_id)->pluck('city_id')
            ->push($this->isIt($user) ? Employee::query()->whereKey($user->employee_id)->value('city_id') : null)
            ->filter()
            ->unique()
            ->values();

        if ($cityIds->isNotEmpty()) {
            OnboardingJourney::query()
                ->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true)->whereIn('city_id', $cityIds))
                ->with([$person, 'contract:id,start_date', 'employee.onboardingJourney'])
                ->latest('started_at')
                ->limit(200)
                ->get()
                ->each(function (OnboardingJourney $journey) use ($user, $deliveries, $today, $row, $rows): void {
                    $mine = fn (string $group): bool => $deliveries->group($journey->employee, $group)['missing']
                        ->contains(fn (array $item): bool => $item['deliverer']?->id === (int) $user->employee_id);

                    if ($journey->completed_at === null) {
                        $due = $journey->dueAfterStart(OnboardingJourneys::ELECTRONICS_DAYS);

                        if ($mine(ChecklistItem::GROUP_ELECTRONICS)) {
                            $rows->push($row($journey, 'electronics', $due !== null && $due->lt($today), $this->link('hr.checklists.pending-delivers')));
                        }

                        if ($mine(ChecklistItem::GROUP_OTHER)) {
                            $rows->push($row($journey, 'other_items', false, $this->link('hr.checklists.pending-delivers')));
                        }
                    }

                    $mug = $deliveries->mug($journey->employee);

                    if ($mug['due'] && ! $mug['delivered'] && $mine(ChecklistItem::GROUP_AFTER_PROBATION)) {
                        $rows->push($row($journey, 'mug', false, $this->link('hr.checklists.pending-delivers')));
                    }
                });
        }

        // The volunteer's own policies and guideline, while their journey is open.
        $own = OnboardingJourney::query()
            ->where('employee_id', $user->employee_id)
            ->whereNull('completed_at')
            ->with([$person])
            ->first();

        if ($own !== null) {
            $acknowledgements = app(PolicyAcknowledgements::class);

            foreach (['policies' => PolicyDocument::KIND_POLICY, 'guideline' => PolicyDocument::KIND_REVIEW] as $step => $kind) {
                if ($acknowledgements->status($own->employee, $kind)['pending']->isNotEmpty()) {
                    $rows->push($row($own, $step, false, $this->link('hr.onboarding.policies')));
                }
            }
        }

        return $rows->values();
    }

    /** Whether the person is IT now (a running contract on a position of the IT department): only then do they hand electronics over. */
    private function isIt(User $user): bool
    {
        return Contract::query()
            ->activeNow()
            ->where('employee_id', $user->employee_id)
            ->whereHas('position.department', fn (Builder $department) => $department->where('code', OnboardingDeliveries::IT_DEPARTMENT_CODE))
            ->exists();
    }

    /**
     * @return Builder<LeaveRequest>
     */
    private function leaveQuery(): Builder
    {
        return LeaveRequest::query()
            ->select(['id', 'leave_balance_id', 'type', 'start_at', 'end_at', 'status', 'is_exceptional', 'hr_approved', 'approved_by', 'approved_at', 'manager_approved_at', 'manager_approved_by', 'created_at', 'updated_at'])
            ->with([
                'leaveBalance:id,contract_id,type_id',
                'leaveBalance.leaveType:id,name_en,name_ar',
                'leaveBalance.contract:id,employee_id',
                'leaveBalance.contract.employee:'.implode(',', [...Employee::NameColumns, 'city_id']),
            ])
            ->limit(self::PerSource);
    }

    /**
     * @return array<string, mixed>
     */
    private function leaveRow(LeaveRequest $leave, string $action): array
    {
        $urgent = $action === 'decide' && $leave->start_at !== null && $leave->start_at->lte(now()->addDays(self::UrgentDays)->endOfDay());

        return [
            ...$this->row(
                "leave:{$leave->id}:{$action}", 'leave', $action, $leave->leaveBalance?->contract?->employee,
                (string) ($leave->leaveBalance?->leaveType?->name ?? ''),
                $action === 'review' ? ($leave->approved_at ?? $leave->updated_at) : $leave->created_at,
                $urgent, $this->link('hr.leave.show', ['leaveRequest' => $leave->id]),
            ),
            'from' => $leave->start_at,
            'to' => $leave->end_at,
            'started' => $action === 'decide' && $leave->start_at !== null && $leave->start_at->isPast(),
            'exceptional' => (bool) $leave->is_exceptional,
            'stale' => $action === 'review' && ($leave->approved_at ?? $leave->updated_at)?->lt(now()->subDays(self::StaleReviewDays)) === true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checklistRow(Checklist $item, string $action, ?CarbonInterface $since): array
    {
        return $this->row("checklist:{$item->id}:{$action}", 'checklist', $action, $item->employee, (string) ($item->item?->name ?? ''), $since, false, $this->link('hr.checklists.index'));
    }

    /**
     * @return array{key: string, source: string, action: string, employee_id: int|null, name: string, words: string, what: string, city: string, since: CarbonInterface|null, urgent: bool, from: CarbonInterface|null, to: CarbonInterface|null, started: bool, exceptional: bool, stale: bool, href: string}
     */
    private function row(string $key, string $source, string $action, ?Employee $employee, string $what, ?CarbonInterface $since, bool $urgent, string $href): array
    {
        return [
            'key' => $key,
            'source' => $source,
            'action' => $action,
            'employee_id' => $employee === null ? null : (int) $employee->id,
            'name' => (string) ($employee?->name ?? '—'),
            'words' => (string) $employee?->secondary_name,
            'what' => $what,
            'city' => City::nameOf($employee?->city_id === null ? null : (int) $employee->city_id),
            'since' => $since,
            'urgent' => $urgent,
            'from' => null,
            'to' => null,
            'started' => false,
            'exceptional' => false,
            'stale' => false,
            'href' => $href,
        ];
    }

    private function isHr(HrViewer $viewer): bool
    {
        return $viewer->isHr() || $viewer->user->isAdministrator();
    }

    /**
     * The profile page is keyed by username, never by id; no username, no link.
     */
    private function profileLink(?Employee $employee): string
    {
        return blank($employee?->username) ? '' : $this->link('hr.employees.show', ['employee' => $employee->username]);
    }

    private function link(string $route, mixed $parameters = []): string
    {
        return Route::has($route) ? route($route, $parameters) : '';
    }
}
