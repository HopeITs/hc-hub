<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\ReportTemplates;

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

/**
 * The MEAL Manager starts a report template for a proposal at a place that has
 * none yet: the chosen lines pending, and the questions of the program
 * template it starts from (the whole active bank with none). A place that
 * already has a template is joined or made separate instead
 * (JoinReportTemplate, CreateReportTemplateForProposal).
 */
final class StartReportTemplate
{
    public function __construct(private ReportTemplatePrefiller $prefiller, private PlaceBridge $places) {}

    /**
     * @param  list<int>  $planIndicatorIds
     */
    public function handle(Proposal $proposal, ReportPlace $place, ?ProgramTemplate $from, array $planIndicatorIds): ReportTemplate
    {
        Gate::authorize('create', ReportTemplate::class);

        return DB::transaction(function () use ($proposal, $place, $from, $planIndicatorIds): ReportTemplate {
            Program::query()->whereKey($place->programId)->lockForUpdate()->firstOrFail();
            $proposal = Proposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($place->isUnset() || ! $proposal->status->isApprovedByDonor()
                || ! collect($this->places->placesOfProposal($proposal))->contains(fn (ReportPlace $candidate): bool => $place->equals($candidate))) {
                throw ValidationException::withMessages(['placement' => __('report_templates.placement_wrong_place')]);
            }
            if (ReportTemplate::query()->atPlace($place)->exists()) {
                throw ValidationException::withMessages(['placement' => __('report_templates.start_place_taken')]);
            }
            if ($from !== null && $from->program_id !== $place->programId) {
                throw ValidationException::withMessages(['programTemplateId' => __('report_templates.start_wrong_program_template')]);
            }

            $template = $this->prefiller->createForPlacement($proposal, $place, $from, array_values(array_unique(array_map(intval(...), $planIndicatorIds))));

            $placement = ReportTemplatePlacement::query()->where('proposal_id', $proposal->id)->atPlace($place)->lockForUpdate()->first() ?? new ReportTemplatePlacement;
            $placement->forceFill([
                'proposal_id' => $proposal->id, 'city_id' => $place->cityId, 'program_id' => $place->programId,
                'center_id' => $place->centerId, 'city_wide' => $place->cityWide, 'status' => TemplatePlacementStatus::Created,
                'report_template_id' => $template->id, 'decided_at' => now(), 'decided_by' => Auth::id(),
            ])->save();

            return $template;
        });
    }
}
