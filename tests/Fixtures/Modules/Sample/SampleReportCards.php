<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Sample;

use App\Support\Modules\Contracts\ReportCardSource;
use Modules\Core\Models\User;

final class SampleReportCards implements ReportCardSource
{
    public function heading(): string
    {
        return 'Sample module';
    }

    public function cards(): array
    {
        return [[
            'key' => 'sample-report',
            'route' => 'sample.index',
            'title' => 'Sample report',
            'lead' => 'What the sample module counts.',
            'icon' => 'nav-chart-line',
            'allows' => fn (User $user): bool => $user->can(SampleServiceProvider::Ability),
        ]];
    }
}
