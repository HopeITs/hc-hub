<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Recruitment;

use Illuminate\Database\Eloquent\Collection;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentEvaluationIndicator;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * Which evaluation indicators apply to a candidate: the general ones, the
 * leadership ones for a leadership grade, those of the position's programme
 * (or its department when it has no programme), and the Center Keeper ones
 * for the positions that take no application.
 */
class RecruitmentEvaluationIndicators
{
    /** @return Collection<int, RecruitmentEvaluationIndicator> */
    public function forPosition(Position $position): Collection
    {
        $position->loadMissing('jobLevel');
        $scopes = ['general'];

        if (in_array((int) $position->jobLevel?->grade, RecruitmentConfig::get('recruitment.requester_job_level_grades', []), true)) {
            $scopes[] = 'leadership';
        }

        if ($position->program_id === null && $position->department_id !== null) {
            $scopes[] = 'department';
        }

        $titles = array_map(
            $this->normalizeTitle(...),
            RecruitmentConfig::get('recruitment.no_application_position_titles', ['Center Keeper', 'مدبرة مركز']),
        );

        if (array_intersect($titles, [
            $this->normalizeTitle($position->title_en),
            $this->normalizeTitle($position->title_ar),
        ]) !== []) {
            $scopes[] = 'position_title';
        }

        return RecruitmentEvaluationIndicator::query()
            ->where('is_active', true)
            ->where(function ($query) use ($scopes, $position): void {
                $query->whereIn('scope', $scopes);

                if ($position->program_id !== null) {
                    $query->orWhere(fn ($programme) => $programme
                        ->where('scope', 'programme')
                        ->where('program_id', $position->program_id));
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, RecruitmentEvaluationIndicator> */
    public function forApplication(RecruitmentApplication $application): Collection
    {
        // Read afresh: a page may have loaded the position with only the columns it shows.
        $positionId = $application->loadMissing('vacancy:id,position_id')->vacancy?->position_id;
        $position = $positionId === null ? null : Position::query()->with('jobLevel')->find($positionId);

        return $position === null ? new Collection : $this->forPosition($position);
    }

    private function normalizeTitle(?string $title): string
    {
        return mb_strtolower(trim((string) $title));
    }
}
