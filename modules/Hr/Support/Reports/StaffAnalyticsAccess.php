<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Reports;

use Modules\Core\Models\User;
use Modules\Hr\Support\Employees\HrAccess;

final class StaffAnalyticsAccess
{
    public static function allows(?User $user): bool
    {
        return self::canViewStatistics($user) || ReportCatalog::visibleTo($user) !== [];
    }

    public static function canViewStatistics(?User $user): bool
    {
        return $user !== null && ($user->isAdministrator() || $user->can('statistics.view'));
    }

    public static function canViewSalaries(?User $user): bool
    {
        return self::canViewStatistics($user) && HrAccess::canViewSalary($user);
    }
}
