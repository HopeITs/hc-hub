<?php

declare(strict_types=1);

namespace Modules\Tracking\Support\Reports;

use App\Support\Modules\Contracts\ReportCardSource;
use Modules\Core\Models\User;

/**
 * Tracking's card in the hub's reports place (hub navigation D6, D9): the
 * Monthly Matrix. The card is shown by the page's own route gate,
 * reports.combined.
 */
final class TrackingReportCards implements ReportCardSource
{
    public function heading(): string
    {
        return 'navigation.group_monitoring_evaluation';
    }

    /**
     * @return list<array{key: string, route: string, title: string, lead: string, icon: string, allows: \Closure(User): bool}>
     */
    public function cards(): array
    {
        return [[
            'key' => 'tracking-monthly-matrix',
            'route' => 'reports.monthly-matrix',
            'title' => 'navigation.monthly_matrix',
            'lead' => 'navigation.monthly_matrix_lead',
            'icon' => 'nav-table',
            'allows' => fn (User $user): bool => $user->can('reports.combined'),
        ]];
    }
}
