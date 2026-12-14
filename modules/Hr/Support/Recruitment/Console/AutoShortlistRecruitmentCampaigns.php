<?php

namespace Modules\Hr\Support\Recruitment\Console;

use Illuminate\Console\Command;
use Modules\Hr\Actions\Recruitment\AutoShortlistService;
use Modules\Hr\Enums\HiringCampaignStatus;
use Modules\Hr\Enums\RecruitmentApplicationStatus;
use Modules\Hr\Models\HiringCampaign;
use Throwable;

/**
 * M4: ranks every closed or expired campaign that still has applications
 * waiting for screening (AutoShortlistService). Closing a campaign by hand
 * ranks it at once; this run catches expiries and the campaigns that were
 * waiting for CVs still being read. Safe to repeat: a ranked campaign has
 * no candidates left.
 */
class AutoShortlistRecruitmentCampaigns extends Command
{
    protected $signature = 'recruitment:auto-shortlist';

    protected $description = 'Shortlist the best-matching applications of closed campaigns and archive the rest silently';

    public function handle(AutoShortlistService $shortlist): int
    {
        $outcomes = [];

        HiringCampaign::query()
            ->whereIn('status', [HiringCampaignStatus::Closed->value, HiringCampaignStatus::Expired->value])
            ->whereHas('applications', fn ($applications) => $applications
                ->whereIn('status', [RecruitmentApplicationStatus::Submitted, RecruitmentApplicationStatus::UnderReview]))
            ->orderBy('id')
            ->each(function (HiringCampaign $campaign) use ($shortlist, &$outcomes): void {
                try {
                    $result = $shortlist->run($campaign);
                    $outcomes[$result['outcome']] = ($outcomes[$result['outcome']] ?? 0) + 1;
                } catch (Throwable $exception) {
                    // One campaign's failure must not hold up the others.
                    report($exception);
                    $outcomes['failed'] = ($outcomes['failed'] ?? 0) + 1;
                }
            });

        $this->info('Automatic shortlist: '.($outcomes === [] ? 'nothing to rank' : collect($outcomes)->map(fn ($count, $outcome) => "{$outcome} {$count}")->implode(', ')).'.');

        return self::SUCCESS;
    }
}
