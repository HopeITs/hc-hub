<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Reports;

use App\Support\Modules\Contracts\ReportCardSource;
use Modules\Core\Models\User;

/**
 * HR's card in the hub's reports place (hub navigation D6, D7): Staff
 * analytics, the one page that holds every HR statistic and report. The card
 * is shown by the page's own landing rule, StaffAnalyticsAccess::allows().
 */
final class HrReportCards implements ReportCardSource
{
    public function heading(): string
    {
        return 'hr_nav.group';
    }

    /**
     * @return list<array{key: string, route: string, title: string, lead: string, icon: string, allows: \Closure(User): bool}>
     */
    public function cards(): array
    {
        return [[
            'key' => 'hr-staff-analytics',
            'route' => 'hr.analytics.index',
            'title' => 'hr_nav.analytics',
            'lead' => 'hr_nav.analytics_lead',
            'icon' => 'nav-chart-line',
            'allows' => fn (User $user): bool => StaffAnalyticsAccess::allows($user),
        ]];
    }
}
