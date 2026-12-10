<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\Proposals;

use App\Enums\MediaCollection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Modules\Tracking\Enums\ProjectStatus;
use Modules\Tracking\Enums\ProposalStatus;
use Modules\Tracking\Enums\ReviewStage;
use Modules\Tracking\Enums\StatusNoteKind;
use Modules\Tracking\Events\ProposalStatusChanged;
use Modules\Tracking\Models\Donor;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalStatusNote;
use Modules\Tracking\Support\ProposalLocationRows;
use Modules\Tracking\Support\ProposalTransitions;
use Modules\Tracking\Support\TransitionResult;

/**
 * Move a proposal along the contracts.md §2 transition table.
 *
 * The row is reloaded under a lock and compared with the status the caller
 * last saw, so two people moving the same proposal never both win. The
 * status, its one audit note and the reminder date commit together;
 * ProposalStatusChanged is dispatched only after that commit.
 *
 * Entering a review status also invites that stage's reviewers (T07) in the
 * same transaction; the optional review meeting is kept on the opening note.
 *
 * @phpstan-import-type Requirement from ProposalTransitions
 */
final class TransitionProposal
{
    /**
     * @param  array{reason?: string, effective_date?: string, meeting_at?: string}  $input
     */
    public function handle(Proposal $proposal, ProposalStatus $to, ProposalStatus $expectedFrom, array $input): TransitionResult
    {
        $result = DB::transaction(function () use ($proposal, $to, $expectedFrom, $input): TransitionResult {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            Gate::authorize('transition', [$locked, $to]);

            $from = $locked->status;

            if ($from !== $expectedFrom) {
                throw ValidationException::withMessages(['status' => __('proposals.stale_status')]);
            }

            $requirements = ProposalTransitions::requirements($from, $to, $locked->kind);

            if ($requirements === null) {
                throw ValidationException::withMessages([
                    'status' => __('proposals.transition_not_allowed', ['from' => $from->label(), 'to' => $to->label()]),
                ]);
            }

            $reviewStage = ReviewStage::forReviewStatus($to);
            $validated = $this->validate($locked, $requirements, $input, $reviewStage !== null);

            $locked->status = $to;
            // Leaving the status drops the hold with it (D-58, W-06): the flag
            // and its reminder belong to a proposal that stayed where it was.
            $locked->on_hold_since = null;
            $locked->status_remind_on = null;
            $locked->save();

            $reason = trim((string) ($validated['reason'] ?? ''));

            $note = ProposalStatusNote::query()->create([
                'proposal_id' => $locked->id,
                'status' => $to,
                'context' => $reason !== '' ? $reason : __('proposals.status_moved_standard_note', ['from' => $from->label(), 'to' => $to->label()]),
                'date' => $validated['effective_date'] ?? today()->toDateString(),
                'meeting_at' => filled($validated['meeting_at'] ?? null) ? CarbonImmutable::parse($validated['meeting_at']) : null,
                'changed_by' => Auth::id(),
                'is_correction' => false,
                'kind' => StatusNoteKind::Transition,
            ]);

            if ($reviewStage !== null) {
                app(InviteDefaultReviewers::class)->handle($locked, $reviewStage);
            }

            ProposalStatusChanged::dispatch($locked->id, $from, $to, Auth::user()?->id);

            return new TransitionResult($note, $this->warnings($locked, $to));
        });

        $proposal->refresh();

        // The framework task opens when the proposal reaches Proposal draft
        // (user decision 2026-11-19); ensure() skips payroll and duplicates.
        if ($to === ProposalStatus::ProposalDraft) {
            app(SyncLogframeTask::class)->ensure($proposal);
        }

        return $result;
    }

    /**
     * Check the move's requirement keys against the input and the proposal.
     * Every failure is reported at once, each under its own key.
     *
     * @param  list<Requirement>  $requirements
     * @param  array{reason?: string, effective_date?: string, meeting_at?: string}  $input
     * @param  bool  $opensReview  only a move into a review status takes a meeting time
     * @return array{reason?: string, effective_date?: string, meeting_at?: string|null}
     */
    private function validate(Proposal $proposal, array $requirements, array $input, bool $opensReview): array
    {
        $rules = ['reason' => ['nullable', 'string', 'max:5000']];
        $messages = [];

        if (in_array('reason', $requirements, true)) {
            $rules['reason'] = ['required', 'string', 'max:5000'];
            $messages['reason.required'] = __('proposals.reason_required');
        }

        if (in_array('reason_min_10', $requirements, true)) {
            $rules['reason'] = ['required', 'string', 'min:10', 'max:5000'];
            $messages['reason.required'] = __('proposals.rejection_reason');
            $messages['reason.min'] = __('proposals.rejection_reason');
        }

        if (in_array('effective_date', $requirements, true)) {
            $rules['effective_date'] = ['required', 'date_format:Y-m-d', 'before_or_equal:today'];
            $messages['effective_date.before_or_equal'] = __('proposals.date_not_future');
        }

        if ($opensReview) {
            $rules['meeting_at'] = ['nullable', 'date', 'after:now'];
            $messages['meeting_at.date'] = __('proposals.meeting_after_now');
            $messages['meeting_at.after'] = __('proposals.meeting_after_now');
        } else {
            unset($input['meeting_at']);
        }

        $validator = Validator::make($input, $rules, $messages);

        $validator->after(function (ValidatorInstance $validator) use ($proposal, $requirements): void {
            foreach ($requirements as $requirement) {
                $message = $this->unmetRequirement($proposal, $requirement);

                if ($message !== null) {
                    $validator->errors()->add($requirement, $message);
                }
            }
        });

        /** @var array{reason?: string, effective_date?: string, meeting_at?: string|null} */
        return $validator->validate();
    }

    /**
     * The message for a requirement the proposal itself does not meet, or
     * null when it is met or is an input rule. No message names an amount.
     *
     * @param  Requirement  $requirement
     */
    private function unmetRequirement(Proposal $proposal, string $requirement): ?string
    {
        $isMet = match ($requirement) {
            'locations' => $proposal->locations()->exists(),
            'locations_complete' => ProposalLocationRows::incompleteRowIds($proposal) === [],
            'donor' => ! Donor::query()->pending()->whereKey($proposal->donor_id)->exists(),
            'planned_dates' => true,
            'budget' => $proposal->requested_budget !== null && $proposal->requested_currency !== null,
            // Y-17: the figure lives on the row, not on the project_proposal
            // pivot. "On every row" (contracts.md §2) is vacuously true for
            // a proposal with none — the `locations` key is what refuses
            // that, and it does so earlier in the table.
            'target_beneficiaries' => ! $proposal->locations()
                ->where(fn ($query) => $query->whereNull('target_beneficiaries')->orWhere('target_beneficiaries', '<', 1))
                ->exists(),
            'final_report' => $this->hasFinalReport($proposal),
            'narrative' => Proposal::isNarrativeComplete($proposal->narrative),
            'reason', 'reason_min_10', 'effective_date' => true,
        };

        if ($isMet) {
            return null;
        }

        return match ($requirement) {
            'locations' => (string) __('proposals.locations_required'),
            'locations_complete' => (string) __('proposals.locations_incomplete'),
            'donor' => (string) __('proposals.donor_request_pending'),
            'planned_dates' => (string) __('proposals.planned_dates_required'),
            'budget' => (string) __('proposals.budget_required'),
            'target_beneficiaries' => (string) __('proposals.beneficiaries_required'),
            'final_report' => (string) __('proposals.final_report_required'),
            'narrative' => (string) __('proposals.narrative_required'),
            'reason', 'reason_min_10', 'effective_date' => null,
        };
    }

    /**
     * D-02c: the final report file is filed and (unless the proposal is
     * self-funded) the donor's acceptance is recorded. The acceptance email
     * is optional.
     */
    private function hasFinalReport(Proposal $proposal): bool
    {
        if (! $proposal->media()->where('collection', MediaCollection::FinalReport)->exists()) {
            return false;
        }

        if ((bool) Donor::query()->whereKey($proposal->donor_id)->value('is_internal')) {
            return true;
        }

        return $proposal->final_report_accepted_on !== null && $proposal->final_report_accepted_by !== null;
    }

    /**
     * Warning keys (contracts.md §6) this move raises. Neither blocks it:
     * all_projects_archived (T04) when a review starts while every linked
     * project is archived; reviewers_unseen (T07, D-15) when the proposal goes
     * to the donor while a reviewer of that stage has not seen it.
     *
     * @return list<string>
     */
    private function warnings(Proposal $proposal, ProposalStatus $to): array
    {
        $submittedStage = ReviewStage::forSubmission($to);

        if ($submittedStage !== null) {
            return $proposal->reviewers()->forStage($submittedStage)->unseen()->exists() ? ['reviewers_unseen'] : [];
        }

        if (ReviewStage::forReviewStatus($to) === null) {
            return [];
        }

        // Y-17: auto-archive when every row of the proposal is archived.
        $allArchived = $proposal->locations()->exists()
            && ! $proposal->locations()->where('status', '!=', ProjectStatus::Archived->value)->exists();

        return $allArchived ? ['all_projects_archived'] : [];
    }
}
