<?php

namespace Modules\Hr\Actions\Recruitment;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\User;
use Modules\Hr\Enums\RecruitmentEventType;
use Modules\Hr\Enums\RecruitmentRequestMode;
use Modules\Hr\Enums\RecruitmentRequestStatus as Status;
use Modules\Hr\Enums\RecruitmentRequestType as Type;
use Modules\Hr\Enums\RecruitmentScopeType;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentRequestVersion;
use Modules\Hr\Models\Vacancy;
use Modules\Hr\Support\Recruitment\Access;
use Throwable;

/**
 * Turns a draft into a submitted request, and freezes what was submitted.
 *
 * A draft is allowed to be half-finished — that is the point of a draft. Every
 * rule the request type carries is therefore enforced here, at the moment the
 * request stops being the requester's private working copy and becomes
 * something other people are asked to decide on.
 */
class RecruitmentRequestSubmissionService
{
    /** Statuses that are still being worked on, so they hold the slot (T3). */
    private const ACTIVE = [Status::Submitted->value, Status::UnderReview->value, Status::ChangesRequested->value, Status::Resubmitted->value];

    /** The requester may still edit in these. */
    private const EDITABLE = [Status::Draft->value, Status::ChangesRequested->value];

    public function __construct(
        private readonly RecruitmentScopeResolver $scopes,
        private readonly RecruitmentRequestStateMachine $states,
        private readonly RecruitmentRequestRevalidator $revalidator,
        private readonly RecruitmentWorkflowInstanceService $workflows,
    ) {}

    /**
     * Submit (T3) or resubmit (T11).
     *
     * Idempotent by design and without a stored key: the row is locked, then
     * the status is read again inside the lock. A second click, a retry after a
     * timeout, or two concurrent requests all find the status already moved on
     * and get the same request back rather than a second version. The unique
     * index on (request_id, version_no) is the last net under that.
     */
    public function submit(User $actor, RecruitmentRequest $request): RecruitmentRequest
    {
        $submitted = $this->submitWithin($actor, $request);

        // Only now, with the request and its workflow committed, is there
        // anything true to tell anybody. Sending from inside the transaction
        // would mean a rollback leaving somebody holding a notice about a
        // request that does not exist.
        app(RecruitmentNotifier::class)->workflowStarted(
            $submitted,
            $submitted->workflowInstances()->latest('id')->first(),
        );

        // M3: the city's accountants and HR Syria are told, once per version.
        app(RecruitmentNotifiedParties::class)->inform($submitted, $actor);

        return $submitted;
    }

    /** Cancel a request the requester still owns (T12 · T14 · T15). */
    public function cancel(User $actor, RecruitmentRequest $request, ?string $reason = null): RecruitmentRequest
    {
        return DB::transaction(function () use ($actor, $request, $reason) {
            $fresh = RecruitmentRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $fresh->requester_user_id !== (int) $actor->getKey()) {
                throw ValidationException::withMessages(['request' => __('hr_recruitment.not_your_request')]);
            }

            // Cancelling twice is the same retry shape as submitting twice.
            if ((int) $fresh->status === Status::Cancelled->value) {
                return $fresh;
            }

            Gate::forUser($actor)->authorize('cancel', $fresh);

            $from = (int) $fresh->status;
            // T12 · T14 · T15 — the table decides which of the three applies.
            $this->states->apply($fresh, 'cancel');

            $this->record($fresh, $actor, [
                'event_type' => RecruitmentEventType::RequestCancelled->value,
                'from_status' => $from,
                'to_status' => Status::Cancelled->value,
                'comment' => $reason,
            ]);

            return $fresh;
        });
    }

    /**
     * Freeze the payload as version N+1 with its position details.
     *
     * Approvals attach to a version, so the version is what must not move. The
     * details row carries the column names RV-1 compares field by field, which
     * is why the draft's own field names are mapped here rather than stored
     * loosely: a field that never lands in a column is a change that silently
     * invalidates nothing.
     *
     * @param  array<string, mixed>  $payload
     */
    public function freezeVersion(RecruitmentRequest $request, User $actor, array $payload): RecruitmentRequestVersion
    {
        $next = (int) $request->versions()->max('version_no') + 1;

        $version = $request->versions()->create([
            'version_no' => $next,
            'snapshot_json' => $payload,
            'created_by_user_id' => $actor->getKey(),
            'submitted_at' => now(),
        ]);

        $version->positionDetail()->create($this->positionDetails($request, $payload));

        return $version;
    }

    /**
     * One active request per subject per type.
     *
     * A fill request tied to a specific vacancy uses that vacancy as its
     * subject. Every other request uses the position. Filling an unassigned
     * seat and removing an approved empty seat from the same position are
     * contradictory intentions and are refused against each other.
     *
     * Rejected and cancelled requests are final and release the subject at once,
     * which is why they are not in self::ACTIVE.
     */
    public function assertNoActiveDuplicate(RecruitmentRequest $request): void
    {
        $type = (int) $request->request_type;
        $vacancyScoped = $type === Type::FillVacancy->value;

        $base = $this->activeDuplicates($type, $request->exists ? $request->getKey() : null);

        if ($vacancyScoped && $request->target_vacancy_id !== null) {
            // Same intention twice, or the opposite intention, on one vacancy.
            $clash = $base
                ->where(function (Builder $subject) use ($request): void {
                    $subject->where('target_vacancy_id', $request->target_vacancy_id)
                        ->orWhereHas('vacancy', fn (Builder $vacancy): Builder => $vacancy->whereKey($request->target_vacancy_id))
                        ->orWhere(fn (Builder $position): Builder => $position
                            ->where('target_position_id', $request->target_position_id)->whereNull('target_vacancy_id')
                            ->whereDoesntHave('vacancy'));
                })
                ->first(['request_number']);

            if ($clash !== null) {
                throw ValidationException::withMessages([
                    'data.vacancy_id' => __('hr_recruitment.duplicate_vacancy_request', [
                        'number' => $clash->request_number,
                    ]),
                ]);
            }

            return;
        }

        if ($request->target_position_id === null) {
            return;
        }

        $clash = $base->where('target_position_id', $request->target_position_id)->first(['request_number']);

        if ($clash !== null) {
            throw ValidationException::withMessages([
                'data.position_id' => __('hr_recruitment.duplicate_position_request', [
                    'number' => $clash->request_number,
                ]),
            ]);
        }
    }

    /**
     * P1: the request form offers only positions a fill request could still
     * be submitted for: one with an open vacancy nobody is already filling or
     * closing, or an empty seat with no such request on the position. The
     * same rule assertNoActiveDuplicate() applies on submit.
     *
     * @param  Builder<Position>  $positions
     * @return Builder<Position>
     */
    public function withoutFillConflictOnPosition(Builder $positions, ?int $except): Builder
    {
        $conflicts = $this->activeDuplicates(Type::FillVacancy->value, $except)
            ->whereColumn('recruitment_requests.target_position_id', 'positions.id');

        return $positions->where(fn (Builder $eligible): Builder => $eligible
            ->whereHas('vacancies', fn (Builder $vacancies): Builder => $this->withoutFillConflictOnVacancy($vacancies->available(), $except))
            ->orWhere(fn (Builder $empty): Builder => $empty
                ->whereDoesntHave('vacancies', fn (Builder $vacancies): Builder => $vacancies->available())
                ->whereNotExists($conflicts->toBase())));
    }

    /**
     * The open vacancies no other active fill or close request already covers.
     *
     * @param  Builder<Vacancy>  $vacancies
     * @return Builder<Vacancy>
     */
    public function withoutFillConflictOnVacancy(Builder $vacancies, ?int $except): Builder
    {
        $conflicts = $this->activeDuplicates(Type::FillVacancy->value, $except)
            ->where(fn (Builder $subject): Builder => $subject
                ->whereColumn('recruitment_requests.target_vacancy_id', 'vacancies.id')
                ->orWhereColumn('recruitment_requests.id', 'vacancies.created_from_request_id')
                ->orWhere(fn (Builder $position): Builder => $position
                    ->whereColumn('recruitment_requests.target_position_id', 'vacancies.position_id')
                    ->whereNull('target_vacancy_id')
                    ->whereDoesntHave('vacancy')));

        return $vacancies->whereNotExists($conflicts->toBase());
    }

    /**
     * The other requests a request of this type would duplicate: the same
     * type, or fill and close against each other, still active (or a fill
     * still blocking its seat).
     *
     * @return Builder<RecruitmentRequest>
     */
    private function activeDuplicates(int $type, ?int $except): Builder
    {
        $fillOrClose = [Type::FillVacancy->value, Type::CloseVacancy->value];

        return RecruitmentRequest::query()
            ->when($except !== null, fn (Builder $query): Builder => $query->whereKeyNot($except))
            ->whereIn('request_type', in_array($type, $fillOrClose, true) ? $fillOrClose : [$type])
            ->where(function (Builder $query) use ($type): void {
                $query->whereIn('status', self::ACTIVE);
                if ($type === Type::FillVacancy->value) {
                    $query->orWhere(fn (Builder $fill): Builder => $fill->blockingFill());
                }
            });
    }

    private function submitWithin(User $actor, RecruitmentRequest $request): RecruitmentRequest
    {
        return DB::transaction(function () use ($actor, $request) {
            $fresh = RecruitmentRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $fresh->requester_user_id !== (int) $actor->getKey()) {
                throw ValidationException::withMessages(['request' => __('hr_recruitment.not_your_request')]);
            }

            // The retry path, checked before the policy runs: once the status has
            // moved on, the submit policy denies — correctly, since the request is
            // no longer editable — and a retry would surface that denial as a
            // failure when the work had in fact succeeded. The requester gets his
            // own request back instead.
            if (! in_array((int) $fresh->status, self::EDITABLE, true)) {
                return $fresh;
            }

            Gate::forUser($actor)->authorize('submit', $fresh);

            $wasDraft = (int) $fresh->status === Status::Draft->value;
            $payload = (array) ($fresh->draft_payload_json ?? []);

            $this->assertComplete($fresh, $payload);
            if ((int) $fresh->mode === RecruitmentRequestMode::Normal->value) {
                app(RecruitmentRequestDraftService::class)->assertCurrentScope($actor, $fresh);
            }
            $this->revalidator->assert($fresh, $payload);
            $this->assertNoActiveDuplicate($fresh);

            $version = $this->freezeVersion($fresh, $actor, $payload);

            // T3 and T11 go through the table like every other move.
            $this->states->apply($fresh, $wasDraft ? 'submit' : 'resubmit');
            $fresh->forceFill(['submitted_at' => now()])->save();

            $this->record($fresh, $actor, [
                'event_type' => $wasDraft ? RecruitmentEventType::RequestSubmitted->value : RecruitmentEventType::VersionCreated->value,
                'request_version_id' => $version->getKey(),
                'from_status' => $wasDraft ? Status::Draft->value : Status::ChangesRequested->value,
                'to_status' => (int) $fresh->status,
            ]);

            // Freeze and start the approval workflow from this exact submitted
            // version before the transaction commits. This keeps submission,
            // versioning, status, and approvals atomic and retry-safe.
            $this->workflows->start($fresh->fresh(), $version);

            return $fresh;
        });
    }

    /**
     * Every field the request type calls mandatory must be present.
     *
     * The lists come straight from the request type matrix. A draft may be
     * missing any of them; a submission may not.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertComplete(RecruitmentRequest $request, array $payload): void
    {
        $missing = [];

        foreach ($this->requiredFields((int) $request->request_type) as $field) {
            $value = $payload[$field] ?? null;

            if ($value === null || $value === '') {
                $missing['data.'.$field] = __('hr_recruitment.required_on_submit', ['field' => __('hr_recruitment.'.$field)]);
            }
        }

        // Picking "other" without saying what it is answers nothing.
        if (($payload['recruitment_reason'] ?? null) === 'other' && blank($payload['other_reason'] ?? null)) {
            $missing['data.other_reason'] = __('hr_recruitment.required_on_submit', ['field' => __('hr_recruitment.other_reason')]);
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }
    }

    /** @return array<int, string> */
    private function requiredFields(int $type): array
    {
        $money = ['salary_amount', 'currency', 'salary_per', 'contract_type_id'];

        // Everything the paper form marks with a star for a recruiting request.
        $recruiting = array_merge([
            'recruitment_reason', 'priority', 'volunteer_type',
            'weekly_hours', 'needed_by_date',
        ], $money);

        return match ($type) {
            Type::FillVacancy->value => array_merge(['volunteers_required'], $recruiting),
            Type::IncreaseHeadcount->value => array_merge(['additional_count'], $recruiting),
            Type::DecreaseHeadcount->value => ['reduce_by', 'reason', 'effective_date'],
            Type::CreatePosition->value => array_merge([
                'program_id', 'city_id', 'department_id', 'job_level_id',
                'title_en', 'title_ar', 'qualifications', 'responsibilities',
                'max_emp', 'direct_manager_id',
            ], $recruiting),
            Type::ClosePosition->value => ['reason', 'effective_date'],
            Type::CloseVacancy->value => ['reason', 'effective_date'],
            default => [],
        };
    }

    /**
     * Map the draft's field names onto the detail columns.
     *
     * effective_date folds into expected_start_date, the two never being asked
     * for by the same request type. tech_manager_id is dropped: D16 took it out
     * of the approval path, so carrying it would be an unclassified field under
     * RV-1.
     *
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function positionDetails(RecruitmentRequest $request, array $payload): array
    {
        $current = $request->target_position_id === null ? null
            : (int) Position::query()->whereKey($request->target_position_id)->value('max_emp');

        $requested = match ((int) $request->request_type) {
            Type::IncreaseHeadcount->value => $current + (int) ($payload['additional_count'] ?? 0),
            Type::DecreaseHeadcount->value => $current - (int) ($payload['reduce_by'] ?? 0),
            Type::CloseVacancy->value => $current - 1,
            Type::CreatePosition->value => (int) ($payload['max_emp'] ?? 1),
            default => $current,
        };

        return [
            'position_id' => $request->target_position_id,
            'program_id' => $payload['program_id'] ?? null,
            'center_id' => $payload['center_id'] ?? null,
            'department_id' => $payload['department_id'] ?? null,
            'job_level_id' => $payload['job_level_id'] ?? null,
            'contract_type_id' => $payload['contract_type_id'] ?? null,
            'direct_supervisor_position_id' => $payload['direct_manager_id'] ?? null,
            'current_headcount' => $current,
            'requested_headcount' => $requested,
            'recruitment_reason' => $payload['recruitment_reason'] ?? null,
            'other_reason' => $payload['other_reason'] ?? null,
            'priority' => $payload['priority'] ?? null,
            'volunteer_type' => $payload['volunteer_type'] ?? null,
            'weekly_hours' => $payload['weekly_hours'] ?? null,
            'volunteer_period_start_date' => $payload['volunteer_period_start_date'] ?? null,
            'volunteer_period_end_date' => $payload['volunteer_period_end_date'] ?? null,
            'role_title_en' => $payload['title_en'] ?? null,
            'role_title_ar' => $payload['title_ar'] ?? null,
            'expected_start_date' => $payload['needed_by_date'] ?? $payload['effective_date'] ?? null,
            'salary_amount' => $payload['salary_amount'] ?? null,
            'currency' => $payload['currency'] ?? null,
            'salary_per' => $payload['salary_per'] ?? null,
            'main_duties' => $payload['responsibilities'] ?? null,
            'required_qualifications' => $payload['qualifications'] ?? null,
            // M4: one keyword per line, as CvAnalyzer::skillTerms() splits them.
            'required_skills' => is_array($payload['skills'] ?? null) && $payload['skills'] !== []
                ? implode("\n", $payload['skills'])
                : null,
            'detailed_explanation' => $payload['detailed_explanation'] ?? null,
            'reason' => $payload['reason'] ?? null,
        ];
    }

    /**
     * D8: the timeline must not be able to roll back the thing it describes.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function record(RecruitmentRequest $request, User $actor, array $attributes): void
    {
        try {
            DB::transaction(fn () => $request->events()->create(array_merge([
                'actor_user_id' => $actor->getKey(),
                'actor_role' => Access::myRole($actor),
                'scope_type' => $this->scopes->scopeType($actor),
                'scope_id' => $this->scopes->scopeType($actor) === RecruitmentScopeType::DirectReports->value
                    ? $this->scopes->position($actor)?->getKey() : null,
            ], $attributes)));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
