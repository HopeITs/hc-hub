<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Reports;

use App\Support\Modules\Contracts\ReportCardSource;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Media requests' card in the hub's reports place (hub navigation D6, D10):
 * Media statistics, one page. The card is shown by the page's own route gate,
 * the MediaRequest policy's viewTeam.
 */
final class MediaReportCards implements ReportCardSource
{
    public function heading(): string
    {
        return 'media_requests.title';
    }

    /**
     * @return list<array{key: string, route: string, title: string, lead: string, icon: string, allows: \Closure(User): bool}>
     */
    public function cards(): array
    {
        return [[
            'key' => 'media-stats',
            'route' => 'media-requests.stats',
            'title' => 'media_requests_reports.stats.title',
            'lead' => 'media_requests_reports.stats.lead',
            'icon' => 'nav-chart-line',
            'allows' => fn (User $user): bool => $user->can('viewTeam', MediaRequest::class),
        ]];
    }
}
