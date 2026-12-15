<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\Targets;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Tracking\Models\Indicator;
use Modules\Tracking\Models\LibraryIndicator;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Support\ProposalFramework;

/**
 * Attach a library entry to a node of a proposal's own framework, as a new
 * `indicators` instance (contracts §12.1, §11.1, D-10a).
 *
 * - Who: `indicators.create`. Terminal proposals are read-only.
 * - Scope: the result is loaded through the proposal's framework (BOLA); the
 *   entry is active and belongs to a program of the proposal's location rows, or
 *   is institutional; the node's level equals the entry's suggested level
 *   when one is set.
 * - Copies only name, code and measure, and maps the frequency to a Period
 *   (calendar frequencies 1:1, the rest keep the column default).
 * - The same entry twice under one node is "already attached" (unique
 *   `(result_id, name)`).
 *
 * Error keys: proposal, library_indicator, result.
 */
final class AttachLibraryIndicatorToResult
{
    /**
     * Attach an entry to any result the indicator form offers: a proposal's
     * node goes through handle() and its checks; a program framework node is
     * locked and checked here. An optional location row scopes the new
     * instance to one place; it must sit in the result's program and, for a
     * proposal node, in that proposal (Y-16, D-93).
     *
     * @throws ValidationException
     */
    public function forResult(Result $result, int $libraryIndicatorId, ?int $locationId = null): Indicator
    {
        Gate::authorize('indicators.create');

        return DB::transaction(function () use ($result, $libraryIndicatorId, $locationId): Indicator {
            $proposal = $result->proposal_id === null ? null : Proposal::query()->findOrFail($result->proposal_id);

            if ($proposal !== null) {
                Gate::authorize('view', $proposal);
            }

            if ($locationId !== null) {
                $location = ProposalLocation::query()->select(['id', 'proposal_id', 'program_id'])->findOrFail($locationId);

                if (($result->program_id !== null && $location->program_id !== $result->program_id)
                    || ($proposal !== null && $location->proposal_id !== $proposal->id)) {
                    $this->refuse('result', __('indicators.this_center_does_not_deliver_the_result_program'));
                }
            }

            if ($proposal !== null) {
                $indicator = $this->handle($proposal, $libraryIndicatorId, $result->id);
            } else {
                $locked = Result::query()->programFramework()->lockForUpdate()->findOrFail($result->id);
                $entry = LibraryIndicator::query()->findOrFail($libraryIndicatorId);

                if (! $entry->is_active) {
                    $this->refuse('library_indicator', __('targets.entry_inactive'));
                }

                if ($entry->program_id !== null && $entry->program_id !== $locked->program_id) {
                    $this->refuse('library_indicator', __('targets.entry_outside_proposal_programs'));
                }

                $indicator = $this->attachEntry($entry, $locked);
            }

            if ($locationId !== null) {
                $indicator->update(['proposal_location_id' => $locationId]);
            }

            return $indicator;
        }, 3);
    }

    /**
     * @throws ValidationException
     */
    public function handle(Proposal $proposal, int $libraryIndicatorId, int $resultId): Indicator
    {
        Gate::authorize('indicators.create');

        return DB::transaction(function () use ($proposal, $libraryIndicatorId, $resultId): Indicator {
            $locked = Proposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isPayroll()) {
                $this->refuse('proposal', __('targets.payroll_has_no_targets'));
            }

            if ($locked->status->isTerminal()) {
                $this->refuse('proposal', __('targets.proposal_read_only'));
            }

            $result = Result::query()->proposalFramework($locked->id)->whereKey($resultId)->firstOrFail();
            $entry = LibraryIndicator::query()->findOrFail($libraryIndicatorId);

            if (! $entry->is_active) {
                $this->refuse('library_indicator', __('targets.entry_inactive'));
            }

            if ($entry->program_id !== null && ! in_array($entry->program_id, ProposalFramework::programIds($locked), true)) {
                $this->refuse('library_indicator', __('targets.entry_outside_proposal_programs'));
            }

            return $this->attachEntry($entry, $result);
        });
    }

    /**
     * Copy the entry onto the node as a new instance. The same entry, or an
     * instance already named like it, under one node is "already attached".
     *
     * @throws ValidationException
     */
    private function attachEntry(LibraryIndicator $entry, Result $result): Indicator
    {
        if ($entry->suggested_level !== null && $entry->suggested_level !== $result->type) {
            $this->refuse('result', __('targets.level_incompatible', ['level' => $entry->suggested_level->label()]));
        }

        $attributes = [
            'name' => $entry->name_ar,
            'result_id' => $result->id,
            'library_indicator_id' => $entry->id,
            'code' => $entry->code,
            'measure' => $entry->measure,
        ];

        $period = $entry->frequency->period();

        if ($period !== null) {
            $attributes['frequency'] = $period;
        }

        if (Indicator::query()->where('result_id', $result->id)
            ->where(fn ($query) => $query->where('name', $entry->name_ar)->orWhere('library_indicator_id', $entry->id))->exists()) {
            $this->refuse('library_indicator', __('targets.already_attached'));
        }

        try {
            return Indicator::query()->create($attributes);
        } catch (UniqueConstraintViolationException) {
            $this->refuse('library_indicator', __('targets.already_attached'));
        }
    }

    /**
     * @throws ValidationException
     */
    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
