<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\RecruitmentInterviewSchedulingService;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/**
 * The interview evaluations a reviewer still owes, as a source of the
 * "Waiting on me" page. It reads the same scope as the interviews page's
 * own "waiting on you" panel (awaitingEvaluationBy), so both list the same
 * interviews. Only an active employee is asked.
 */
final class EvaluationWorkItems implements WorkItemSource
{
    public function key(): string
    {
        return 'recruitment-evaluation';
    }

    public function label(): string
    {
        return (string) __('waiting.sources.recruitment-evaluation');
    }

    public function allows(User $user): bool
    {
        return RecruitmentInterviewSchedulingService::isActiveUser($user) && $this->pending($user)->exists();
    }

    public function href(User $user): ?string
    {
        return Route::has('hr.recruitment.interviews.index') ? route('hr.recruitment.interviews.index') : null;
    }

    public function count(User $user): int
    {
        return RecruitmentInterviewSchedulingService::isActiveUser($user) ? $this->pending($user)->count() : 0;
    }

    public function items(User $user): array
    {
        if (! RecruitmentInterviewSchedulingService::isActiveUser($user)) {
            return [];
        }

        return array_values($this->pending($user)
            ->with('application.applicant')
            ->orderBy('recruitment_interviews.outcome_recorded_at')
            ->orderBy('recruitment_interviews.id')
            ->get()
            ->map(fn (RecruitmentInterview $interview): array => [
                'ref' => "recruitment-evaluation:{$interview->getKey()}",
                'title' => (string) ($interview->application?->applicant->full_name ?? __('hr_recruitment.applicant_ui.evaluations.my_title')),
                'context' => (string) __('waiting.evaluation_needed'),
                'href' => route('hr.recruitment.interviews.show', ['interviewId' => $interview->getKey()]).'#my-evaluation',
                'since' => $interview->outcome_recorded_at ?? $interview->scheduled_at,
                'urgent' => false,
            ])
            ->all());
    }

    /**
     * @return Builder<RecruitmentInterview>
     */
    private function pending(User $user): Builder
    {
        RecruitmentConfig::load();

        return RecruitmentInterview::query()->awaitingEvaluationBy($user);
    }
}
