<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Settings;

use App\Support\Modules\Contracts\SettingCardSource;
use Modules\Core\Models\User;

/**
 * HR's reference tables as cards of the one Settings place (hub navigation
 * D21), one per tab of HR settings. A card opens HR settings on its tab
 * (hr.settings.index?tab=<key>); its rule is the page's (project-basics.view)
 * and the tab's own (viewAny on the table's model, as the tab's mount checks).
 */
final class HrSettingCards implements SettingCardSource
{
    /** A sidebar icon per table. */
    private const array Icons = [
        'contract-types' => 'nav-file-text',
        'leave-types' => 'nav-calendar-range',
        'annual-leave-rules' => 'nav-calendar',
        'termination-reasons' => 'nav-file-clock',
        'checklist-items' => 'nav-list-checks',
        'job-levels' => 'nav-layers',
        'departments' => 'nav-users',
        'course-categories' => 'nav-library-big',
    ];

    public function heading(): string
    {
        return 'settings_hub.headings.hr';
    }

    public function cards(): array
    {
        return array_map(fn (string $table): array => [
            'key' => 'hr-'.$table,
            'route' => 'hr.settings.index',
            'parameters' => ['tab' => $table],
            'title' => 'hr_settings.tabs.'.$table,
            'lead' => 'settings_hub.leads.hr-'.$table,
            'icon' => self::Icons[$table] ?? 'nav-settings',
            'allows' => fn (User $user): bool => $user->can('project-basics.view') && $user->can('viewAny', ReferenceTables::get($table)['model']),
        ], ReferenceTables::keys());
    }
}
