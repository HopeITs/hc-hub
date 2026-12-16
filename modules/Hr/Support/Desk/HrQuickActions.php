<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Desk;

use App\Support\Modules\Contracts\QuickActionSource;
use Modules\Core\Models\User;
use Modules\Hr\Models\News;
use Modules\Hr\Support\Employees\HrAccess;

/**
 * HR's five "New …" actions (hub-nav D14), offered in Ctrl+K and as Desk
 * tiles through App\Support\Desk\Shortcuts. Each is shown by hc-hr's rule for
 * it; Shortcuts adds the sidebar's rule for the page it opens, so an action
 * never shows to someone the page itself refuses.
 *
 * Registered with the module registry (HrServiceProvider::registerDesk).
 */
final class HrQuickActions implements QuickActionSource
{
    public function actions(): array
    {
        return [
            [
                'key' => 'hr-leave',
                'route' => 'hr.leave.index',
                'icon' => 'calendar-days',
                'label' => 'hr_nav.new.leave',
                'allows' => fn (User $user): bool => $user->can('leaves.create') && $user->can('leaves.view-own'),
            ],
            [
                'key' => 'hr-leave-for-employee',
                'route' => 'hr.leave.team',
                'icon' => 'calendar',
                'label' => 'hr_nav.new.leave_for_employee',
                'allows' => fn (User $user): bool => $user->can('leaves.create')
                    && $user->can('leaves.view-all')
                    && (HrAccess::isHr($user) || HrAccess::isSuperAdmin($user)),
            ],
            [
                'key' => 'hr-employee',
                'route' => 'hr.employees.index',
                'icon' => 'user-plus',
                'label' => 'hr_nav.new.employee',
                'allows' => fn (User $user): bool => $user->can('employees.create'),
            ],
            [
                'key' => 'hr-contract',
                'route' => 'hr.contracts.index',
                'icon' => 'document-text',
                'label' => 'hr_nav.new.contract',
                'allows' => fn (User $user): bool => $user->can('contracts.create') && HrAccess::canViewSalary($user),
            ],
            // The news form is its own page; NewsPolicy::create (news.create, and a manager or HR) guards it.
            [
                'key' => 'hr-news',
                'route' => 'hr.news.create',
                'icon' => 'newspaper',
                'label' => 'hr_nav.new.news',
                'allows' => fn (User $user): bool => $user->can('create', News::class),
                'direct' => true,
            ],
        ];
    }
}
