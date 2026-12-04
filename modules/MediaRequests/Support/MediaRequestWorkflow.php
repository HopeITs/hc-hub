<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use App\Models\Activity;
use App\Notifications\ActivityRecorder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Exceptions\InvalidMediaRequestTransition;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;

/**
 * Every change to a media request goes through here, in the same steps:
 *
 *   1. the request must be in a status the step leaves from
 *      (InvalidMediaRequestTransition otherwise);
 *   2. MediaRequestPolicy decides whether this person may take it;
 *   3. the request moves and saves, and one activity
 *      "media_request.{step}" is written (no automatic "updated" row);
 *   4. MediaRequestStepTaken is raised after the commit, once per call.
 *
 * Callers pass already-validated form input (service, type, item_code,
 * answers...). Notifications and files are not handled here.
 */
final class MediaRequestWorkflow
{
    /**
     * What a filed request may carry from the form.
     */
    private const array Filed = [
        'program_id', 'city_id', 'service', 'type', 'item_code', 'title', 'description', 'answers',
        'needed_by', 'rush_reason', 'delivery_channel', 'delivery_contact', 'archive_name',
    ];

    /**
     * What the requester may change while the request is editable.
     */
    private const array Editable = [
        'program_id', 'city_id', 'item_code', 'title', 'description', 'answers', 'needed_by',
        'rush_reason', 'delivery_channel', 'delivery_contact',
    ];

    /**
     * Columns left out of an activity's changes.
     */
    private const array Unlogged = ['created_at', 'updated_at', 'status_changed_at'];

    public function __construct(
        private readonly MediaTeam $team,
        private readonly ActivityRecorder $activities,
    ) {}

    // ------------------------------------------------------------------
    // Filing
    // ------------------------------------------------------------------

    /**
     * File a request. It waits for the program approver when the program has
     * one other than the requester, otherwise for the media manager. A team
     * member may file for someone else by passing requester_id.
     *
     * @param  array{service: string, type: string, item_code: string, title: string, program_id?: int|null, city_id?: int|null, description?: string|null, answers?: array<string, mixed>|null, needed_by?: string|null, rush_reason?: string|null, delivery_channel?: string|null, delivery_contact?: string|null, archive_name?: string|null, requester_id?: int|null}  $attributes
     */
    public function submit(User $actor, array $attributes): MediaRequest
    {
        Gate::forUser($actor)->authorize('create', MediaRequest::class);

        $requesterId = (int) ($attributes['requester_id'] ?? $actor->employee_id);

        if ($requesterId !== (int) $actor->employee_id && ! $this->team->isMember($actor)) {
            throw new AuthorizationException;
        }

        $programId = isset($attributes['program_id']) ? (int) $attributes['program_id'] : null;
        $needsProgram = $this->needsProgramApproval($requesterId, $programId);

        return $this->file($actor, 'submitted', (string) $attributes['service'], [
            ...Arr::only($attributes, self::Filed),
            'requester_id' => $requesterId,
            'needs_program_approval' => $needsProgram,
            ...$this->entry($requesterId, $needsProgram),
        ], array_filter([
            'service' => $attributes['service'],
            'type' => $attributes['type'],
            'for' => $requesterId !== (int) $actor->employee_id ? $requesterId : null,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * A ready file from HC_PACK: no details and no approvals, straight to
     * delivery; any team member sends the files.
     *
     * @param  array{title: string, pack_files: list<string>, description?: string|null, item_code?: string, program_id?: int|null, city_id?: int|null}  $attributes
     */
    public function requestPack(User $actor, array $attributes): MediaRequest
    {
        Gate::forUser($actor)->authorize('create', MediaRequest::class);

        return $this->file($actor, 'pack_requested', '000', [
            'item_code' => 'HCPACK',
            ...Arr::only($attributes, ['title', 'description', 'pack_files', 'item_code', 'program_id', 'city_id']),
            'requester_id' => $actor->employee_id,
            'service' => '000',
            'type' => 'pack',
            'status' => Status::Delivery,
            'needs_program_approval' => false,
        ], ['files' => count($attributes['pack_files'])]);
    }

    /**
     * Direct edit while the request waits for approval or for information. A
     * different program means a different approver: an approval given for
     * the old one does not carry over. Nothing changed, nothing recorded.
     *
     * @param  array<string, mixed>  $attributes  any of the Editable columns
     */
    public function update(MediaRequest $r, User $actor, array $attributes): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'edited', 'update', Status::editable());

        $from = $r->status;
        $r->fill(Arr::only($attributes, self::Editable));

        if (! $r->isDirty(self::Editable)) {
            return $r;
        }

        if ($r->isDirty('program_id') && in_array($r->status, [Status::ProgramApproval, Status::MediaApproval], true)) {
            $needsProgram = $this->needsProgramApproval((int) $r->requester_id, $r->program_id);
            $r->fill([
                'needs_program_approval' => $needsProgram,
                'program_approver_id' => null,
                'program_approved_at' => null,
            ]);
            $entry = $this->entry((int) $r->requester_id, $needsProgram);
            $r->fill(Arr::except($entry, 'status'));
            $this->move($r, $entry['status']);
        }

        return $this->commit($r, $actor, 'edited', $from);
    }

    // ------------------------------------------------------------------
    // Approvals
    // ------------------------------------------------------------------

    public function approveProgram(MediaRequest $r, User $actor, ?string $note = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'program_approved', 'approveProgram', [Status::ProgramApproval]);

        $from = $r->status;
        $r->fill(['program_approver_id' => $actor->employee_id, 'program_approved_at' => now()]);
        $entry = $this->entry((int) $r->requester_id, false);
        $r->fill(Arr::except($entry, 'status'));
        $this->move($r, $entry['status']);

        return $this->commit($r, $actor, 'program_approved', $from, ['note' => $this->cleanNote($note)]);
    }

    /**
     * Release the request to the team, or straight to one member.
     */
    public function approveMedia(MediaRequest $r, User $actor, string $priority, ?string $plannedFor = null, ?int $assigneeId = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'media_approved', 'approveMedia', [Status::MediaApproval]);

        Validator::make(['priority' => $priority, 'plannedFor' => $plannedFor, 'assigneeId' => $assigneeId], [
            'priority' => ['required', Rule::in(config('media-requests.priorities', []))],
            'plannedFor' => ['nullable', 'date', 'after_or_equal:today'],
            'assigneeId' => ['nullable', Rule::in($this->memberEmployeeIds())],
        ])->validate();

        $from = $r->status;
        $r->fill([
            'media_approver_id' => $actor->employee_id,
            'media_approved_at' => now(),
            'priority' => $priority,
            'planned_for' => $plannedFor ?: null,
        ]);

        if ($assigneeId === null) {
            $this->move($r, Status::ToClaim);

            return $this->commit($r, $actor, 'media_approved', $from);
        }

        $r->assignee_id = $assigneeId;
        $this->move($r, Status::Assigned);

        return $this->commit($r, $actor, 'media_approved', $from, context: ['assignee_id' => $assigneeId]);
    }

    // ------------------------------------------------------------------
    // Taking and doing the work
    // ------------------------------------------------------------------

    /**
     * Give it to a team member: after approval, or to re-assign work.
     */
    public function assign(MediaRequest $r, User $actor, int $assigneeId): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'assigned', 'assign', [Status::ToClaim, Status::Assigned, Status::InProgress]);

        Validator::make(['assigneeId' => $assigneeId], [
            'assigneeId' => ['required', Rule::in($this->memberEmployeeIds())],
        ])->validate();

        $from = $r->status;
        $r->assignee_id = $assigneeId;
        $this->move($r, Status::Assigned);

        return $this->commit($r, $actor, 'assigned', $from, context: ['assignee_id' => $assigneeId]);
    }

    /**
     * "I'll take it."
     */
    public function claim(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'claimed', 'claim', [Status::ToClaim]);

        $from = $r->status;
        $r->assignee_id = $actor->employee_id;
        $this->move($r, Status::Assigned);

        return $this->commit($r, $actor, 'claimed', $from, context: ['assignee_id' => $actor->employee_id]);
    }

    public function start(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'started', 'start', [Status::Assigned]);

        $from = $r->status;
        $this->move($r, Status::InProgress);

        return $this->commit($r, $actor, 'started', $from);
    }

    /**
     * Show the direction early; the request stays with the designer.
     *
     * @param  list<string>  $fileNames  files the caller already stored
     */
    public function shareDraft(MediaRequest $r, User $actor, ?string $link, array $fileNames = [], ?string $note = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'draft_shared', 'work', [Status::InProgress]);

        $link = $this->linkOrFiles($link, $fileNames);
        $r->draft_link = $link ?? $r->draft_link;

        return $this->commit($r, $actor, 'draft_shared', $r->status, [
            'note' => $this->cleanNote($note),
            'files' => $fileNames === [] ? null : $fileNames,
        ]);
    }

    /**
     * The first version goes to the media manager's internal check; once that
     * passed, later versions go straight to the requester. LinkedIn photos go
     * to publishing once the text is cleared, else to the text check.
     *
     * @param  list<string>  $fileNames  files the caller already stored
     */
    public function sendResult(MediaRequest $r, User $actor, ?string $link, array $fileNames = [], ?string $note = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'result_sent', 'work', [Status::InProgress]);

        $from = $r->status;
        $link = $this->linkOrFiles($link, $fileNames);
        $r->result_link = $link ?? ($fileNames !== [] ? null : $r->result_link);

        if ($r->isLinkedIn()) {
            $this->move($r, $r->text_ok_at !== null ? Status::Publishing : Status::TextReview);
        } else {
            $this->move($r, $r->internal_ok ? Status::RequesterReview : Status::InternalReview);
        }

        return $this->commit($r, $actor, 'result_sent', $from, [
            'note' => $this->cleanNote($note),
            'files' => $fileNames === [] ? null : $fileNames,
        ]);
    }

    // ------------------------------------------------------------------
    // Reviews
    // ------------------------------------------------------------------

    /**
     * Photography and filming end here: the link sent is the delivery.
     */
    public function approveInternal(MediaRequest $r, User $actor, ?string $archiveName = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'internal_approved', 'reviewInternal', [Status::InternalReview]);

        $from = $r->status;
        $r->internal_ok = true;

        if ($r->shortPath()) {
            $r->fill(['archive_link' => $r->result_link, 'archive_name' => $archiveName, 'delivered_at' => now()]);
            $this->move($r, Status::Delivered);

            return $this->commit($r, $actor, 'delivered', $from);
        }

        $this->move($r, Status::RequesterReview);

        return $this->commit($r, $actor, 'internal_approved', $from);
    }

    public function returnToDesigner(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'returned_to_designer', 'reviewInternal', [Status::InternalReview]);

        $note = $this->requiredNote($note);
        $from = $r->status;
        $this->move($r, Status::InProgress);

        return $this->commit($r, $actor, 'returned_to_designer', $from, ['note' => $note]);
    }

    public function approveResult(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'result_approved', 'reviewResult', [Status::RequesterReview]);

        $from = $r->status;
        $this->move($r, $r->needsProduction() ? Status::Production : Status::Delivery);

        return $this->commit($r, $actor, 'result_approved', $from);
    }

    public function requestChanges(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'changes_requested', 'reviewResult', [Status::RequesterReview]);

        $note = $this->requiredNote($note);
        $from = $r->status;
        $r->revisions++;
        $this->move($r, Status::InProgress);

        return $this->commit($r, $actor, 'changes_requested', $from, ['note' => $note], ['revisions' => $r->revisions]);
    }

    // ------------------------------------------------------------------
    // Finishing
    // ------------------------------------------------------------------

    /**
     * Printing or outside production is finished.
     */
    public function markReady(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'ready', 'markReady', [Status::Production]);

        $from = $r->status;
        $this->move($r, Status::Delivery);

        return $this->commit($r, $actor, 'ready', $from);
    }

    /**
     * Every request ends delivered with an archive link; an HC_PACK file needs none.
     */
    public function deliver(MediaRequest $r, User $actor, ?string $archiveLink = null, ?string $archiveName = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'delivered', 'deliver', [Status::Delivery]);

        $from = $r->status;

        if ($r->isPack()) {
            $r->assignee_id ??= $actor->employee_id;
            $r->delivered_at = now();
            $this->move($r, Status::Delivered);

            return $this->commit($r, $actor, 'delivered', $from, context: ['pack' => true]);
        }

        $r->fill([
            'archive_link' => $this->validLink((string) $archiveLink, 'archive_link'),
            'archive_name' => $archiveName,
            'delivered_at' => now(),
        ]);
        $this->move($r, Status::Delivered);

        return $this->commit($r, $actor, 'delivered', $from);
    }

    // ------------------------------------------------------------------
    // LinkedIn posts
    // ------------------------------------------------------------------

    /**
     * The text was checked beside the photo work. An edited text is kept as
     * answers.finalText; photos already waiting move on to publishing.
     */
    public function approveText(MediaRequest $r, User $actor, ?string $finalText = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'text_approved', 'reviewText',
            [Status::ToClaim, Status::Assigned, Status::InProgress, Status::TextReview],
            $r->isLinkedIn() && $r->text_ok_at === null);

        $finalText = trim((string) $finalText);
        $from = $r->status;
        $r->fill(['text_ok_at' => now(), 'text_ok_by' => $actor->employee_id]);

        if ($finalText !== '' && $finalText !== trim((string) $r->answer('postText'))) {
            $r->answers = ['finalText' => mb_substr($finalText, 0, 5000)] + ($r->answers ?? []);
        }

        if ($r->status === Status::TextReview) {
            $this->move($r, Status::Publishing);
        }

        return $this->commit($r, $actor, 'text_approved', $from);
    }

    /**
     * Posted on LinkedIn: the link to the post closes the request.
     */
    public function publish(MediaRequest $r, User $actor, string $link, ?string $archiveName = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'published', 'publish', [Status::Publishing]);

        $from = $r->status;
        $r->fill([
            'archive_link' => $this->validLink($link, 'link'),
            'archive_name' => $archiveName,
            'delivered_at' => now(),
        ]);
        $this->move($r, Status::Delivered);

        return $this->commit($r, $actor, 'published', $from);
    }

    // ------------------------------------------------------------------
    // Side paths
    // ------------------------------------------------------------------

    public function askInfo(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'info_requested', 'askInfo',
            [Status::ProgramApproval, Status::MediaApproval, Status::ToClaim, Status::Assigned, Status::InProgress]);

        $note = $this->requiredNote($note);
        $from = $r->status;
        $r->return_to = $r->status;
        $this->move($r, Status::NeedsInfo);

        return $this->commit($r, $actor, 'info_requested', $from, ['note' => $note]);
    }

    public function reply(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'replied', 'reply', [Status::NeedsInfo]);

        $note = $this->requiredNote($note);
        $from = $r->status;
        $back = $r->return_to ?? Status::MediaApproval;
        $r->return_to = null;
        $this->move($r, $back);

        return $this->commit($r, $actor, 'replied', $from, ['note' => $note]);
    }

    public function reject(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'rejected', 'reject', [Status::ProgramApproval, Status::MediaApproval]);

        $note = $this->requiredNote($note);
        $from = $r->status;
        $this->move($r, Status::Rejected);

        return $this->commit($r, $actor, 'rejected', $from, ['note' => $note]);
    }

    /**
     * Postpone, with a reason. Whichever side postponed it owns it while it
     * waits, and resumes it.
     */
    public function hold(MediaRequest $r, User $actor, string $note): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'held', 'hold',
            array_values(array_filter(Status::open(), fn (Status $status): bool => ! in_array($status, [Status::OnHold, Status::NeedsInfo], true))));

        $note = $this->requiredNote($note);
        $from = $r->status;
        $r->fill([
            'return_to' => $r->status,
            'held_by' => $r->status === Status::ProgramApproval ? 'program_manager' : 'media_manager',
        ]);
        $this->move($r, Status::OnHold);

        return $this->commit($r, $actor, 'held', $from, ['note' => $note]);
    }

    public function resume(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'resumed', 'resume', [Status::OnHold]);

        $from = $r->status;
        $back = $r->return_to ?? Status::MediaApproval;
        $r->fill(['return_to' => null, 'held_by' => null]);
        $this->move($r, $back);

        return $this->commit($r, $actor, 'resumed', $from);
    }

    /**
     * Withdraw an open request, not once it is being handed over.
     */
    public function cancel(MediaRequest $r, User $actor, ?string $note = null): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'cancelled', 'cancel', Status::open(), $r->status !== Status::Delivery);

        $from = $r->status;
        $this->move($r, Status::Cancelled);

        return $this->commit($r, $actor, 'cancelled', $from, ['note' => $this->cleanNote($note)]);
    }

    /**
     * Remind whoever holds the request. Not a status change.
     */
    public function nudge(MediaRequest $r, User $actor): MediaRequest
    {
        $this->authorizeStep($r, $actor, 'nudged', 'nudge', Status::open());

        $r->last_nudged_at = now();
        $owner = $r->owner();
        $target = match ($owner) {
            'requester' => $r->requester_id,
            'assignee' => $r->assignee_id,
            default => null,
        };

        return $this->commit($r, $actor, 'nudged', $r->status, ['owner' => $owner, 'target' => $target], ['owner' => $owner, 'target' => $target]);
    }

    /**
     * A message on an open request; recorded as "commented" without moving it.
     */
    public function comment(MediaRequest $r, User $actor, string $body): MediaRequestComment
    {
        $this->authorizeStep($r, $actor, 'commented', 'comment', Status::open());

        $body = trim($body);
        Validator::make(['body' => $body], ['body' => ['required', 'string', 'max:2000']])->validate();

        $comment = DB::transaction(function () use ($r, $actor, $body): MediaRequestComment {
            $comment = Activity::withoutRecording(fn (): MediaRequestComment => $r->comments()->create([
                'employee_id' => $actor->employee_id,
                'body' => $body,
            ]));
            $this->record($r, 'commented', [], $r->status, ['note' => mb_substr($body, 0, 300)]);

            return $comment;
        });

        MediaRequestStepTaken::dispatch($r, 'commented', $r->status, $r->status, $actor->employee_id, ['comment_id' => $comment->id]);

        return $comment;
    }

    // ------------------------------------------------------------------
    // Rules
    // ------------------------------------------------------------------

    /**
     * Requests from the program's own approver skip the program step; so do
     * requests without a program, or for a program nobody approves.
     */
    public function needsProgramApproval(int $requesterEmployeeId, ?int $programId): bool
    {
        if ($programId === null) {
            return false;
        }

        $approver = $this->team->programApprover(Program::query()->find($programId));

        return $approver !== null && (int) $approver->employee_id !== $requesterEmployeeId;
    }

    /**
     * A program or department manager's own request needs no word from the
     * media manager: it goes straight to the team at normal priority.
     */
    public function skipsMediaApproval(int $requesterEmployeeId): bool
    {
        return $this->team->approvedProgramIds($this->team->userOf($requesterEmployeeId)) !== [];
    }

    /**
     * Where a request stands once filed, or once its program step is done.
     *
     * @return array{status: Status, priority?: string}
     */
    private function entry(int $requesterEmployeeId, bool $needsProgram): array
    {
        return match (true) {
            $needsProgram => ['status' => Status::ProgramApproval],
            $this->skipsMediaApproval($requesterEmployeeId) => ['status' => Status::ToClaim, 'priority' => 'normal'],
            default => ['status' => Status::MediaApproval],
        };
    }

    /**
     * Refuse a step the status does not allow, then ask the policy.
     *
     * @param  list<Status>  $from
     */
    private function authorizeStep(MediaRequest $r, User $actor, string $step, string $ability, array $from, bool $allowed = true): void
    {
        if (! $allowed || ! in_array($r->status, $from, true)) {
            throw InvalidMediaRequestTransition::from($r, $step);
        }

        Gate::forUser($actor)->authorize($ability, $r);
    }

    /**
     * Employee ids of the media team, for picking an assignee.
     *
     * @return list<int>
     */
    private function memberEmployeeIds(): array
    {
        return array_values(array_map(intval(...), $this->team->members()->pluck('employee_id')->filter()->all()));
    }

    /**
     * A draft or a result is a link, stored files, or both; at least one.
     *
     * @param  list<string>  $fileNames
     */
    private function linkOrFiles(?string $link, array $fileNames): ?string
    {
        $link = trim((string) $link);
        $link = $link === '' ? null : $link;

        Validator::make(['link' => $link, 'files' => $fileNames], [
            'link' => ['nullable', 'required_without:files', 'url:http,https', 'max:500'],
            'files' => ['array'],
            'files.*' => ['string'],
        ])->validate();

        return $link;
    }

    private function validLink(string $link, string $field): string
    {
        $link = trim($link);

        Validator::make([$field => $link], [$field => ['required', 'url:http,https', 'max:500']])->validate();

        return $link;
    }

    private function requiredNote(?string $note): string
    {
        return $this->cleanNote($note)
            ?? throw ValidationException::withMessages(['note' => __('media_requests.errors.note_required')]);
    }

    private function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 2000);
    }

    private function move(MediaRequest $r, Status $to): void
    {
        $r->status = $to;
        $r->status_changed_at = now();
    }

    /**
     * Create the request with the next reference; two people filing at once
     * retry with the next number (up to three tries).
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $properties
     */
    private function file(User $actor, string $step, string $service, array $attributes, array $properties): MediaRequest
    {
        $create = function () use ($step, $service, $attributes, $properties): MediaRequest {
            $request = Activity::withoutRecording(fn (): MediaRequest => MediaRequest::query()->create([
                ...$attributes,
                'reference' => MediaRequestReference::next($service),
                'status_changed_at' => now(),
            ]));
            $this->record($request, $step, [], null, $properties);

            return $request;
        };

        for ($attempt = 1; ; $attempt++) {
            try {
                $request = DB::transaction($create);

                break;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }

        MediaRequestStepTaken::dispatch($request, $step, null, $request->status, $actor->employee_id);

        return $request;
    }

    /**
     * Save the moved request and record the step in one transaction, then
     * raise the event (after commit).
     *
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $context
     */
    private function commit(MediaRequest $r, User $actor, string $step, ?Status $from, array $properties = [], array $context = []): MediaRequest
    {
        DB::transaction(function () use ($r, $step, $from, $properties): void {
            $changes = $this->pendingChanges($r);
            Activity::withoutRecording(fn (): bool => $r->save());
            $this->record($r, $step, $changes, $from, $properties);
        });

        MediaRequestStepTaken::dispatch($r, $step, $from, $r->status, $actor->employee_id, $context);

        return $r;
    }

    /**
     * One "media_request.{step}" activity. Not fanned out: media request
     * notifications listen to MediaRequestStepTaken instead.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     * @param  array<string, mixed>  $properties
     */
    private function record(MediaRequest $r, string $step, array $changes, ?Status $from, array $properties): void
    {
        $this->activities->record($r, 'media_request.'.$step, $changes, [
            'employee_id' => $r->requester_id,
            'reference' => $r->reference,
            'from' => $from?->value,
            'to' => $r->status->value,
            ...array_filter($properties, fn (mixed $value): bool => $value !== null),
        ], notify: false);
    }

    /**
     * Old and new stored values of every column about to be saved.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function pendingChanges(MediaRequest $r): array
    {
        $changes = [];

        foreach ($r->getDirty() as $column => $new) {
            if (in_array($column, self::Unlogged, true)) {
                continue;
            }

            $old = $r->getRawOriginal($column);

            if (in_array($column, ['answers', 'pack_files'], true)) {
                $old = is_string($old) ? json_decode($old, true) : $old;
                $new = is_string($new) ? json_decode($new, true) : $new;
            }

            $changes[$column] = [$old, $new];
        }

        return $changes;
    }
}
