<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\ReportTemplates;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Program;
use Modules\Tracking\Enums\TemplatePlacementStatus;
use Modules\Tracking\Models\ProgramTemplate;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplatePlacement;
use Modules\Tracking\Support\Reporting\PlaceBridge;
use Modules\Tracking\Support\Reporting\ReportPlace;
use Modules\Tracking\Support\ReportTemplatePrefiller;

final class CreateReportTemplateForProposal
{
    public function __construct(private ReportTemplatePrefiller $prefiller, private PlaceBridge $places) {}

    /**
     * `$from` seeds the questions and who enters the lines; `$planIndicatorIds`
     * narrows the lines (all the place's lines when null).
     *
     * @param  list<int>|null  $planIndicatorIds
     */
    public function handle(Proposal $proposal, ReportPlace $place, string $expectedStatus = 'pending', ?ProgramTemplate $from = null, ?array $planIndicatorIds = null): ReportTemplate
    {
        Gate::authorize('report-templates.manage');

        return DB::transaction(function () use ($proposal, $place, $expectedStatus, $from, $planIndicatorIds): ReportTemplate {
            Program::query()->whereKey($place->programId)->lockForUpdate()->firstOrFail();
            $proposal = Proposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            $placement = $this->prefiller->lockedPlacementForDecision($proposal, $place)
                ?? throw (new ModelNotFoundException)->setModel(ReportTemplatePlacement::class);
            Gate::authorize('manage', $placement);

            if ($placement->status !== TemplatePlacementStatus::Pending || $expectedStatus !== 'pending') {
                throw ValidationException::withMessages(['placement' => __('report_templates.placement_stale')]);
            }
            if ($place->isUnset() || ! $proposal->status->isApprovedByDonor()
                || ! collect($this->places->placesOfProposal($proposal))->contains(fn (ReportPlace $candidate): bool => $place->equals($candidate))) {
                throw ValidationException::withMessages(['placement' => __('report_templates.placement_wrong_place')]);
            }

            if ($from !== null && $from->program_id !== $place->programId) {
                throw ValidationException::withMessages(['programTemplateId' => __('report_templates.start_wrong_program_template')]);
            }

            $template = $this->prefiller->createForPlacement($proposal, $place, $from, $planIndicatorIds);
            $placement->forceFill(['status' => TemplatePlacementStatus::Created, 'report_template_id' => $template->id, 'decided_at' => now(), 'decided_by' => Auth::id()])->save();

            return $template;
        });
    }
}
