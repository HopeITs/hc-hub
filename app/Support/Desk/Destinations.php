<?php

declare(strict_types=1);

namespace App\Support\Desk;

use App\Support\Modules\Contracts\DestinationSource;
use App\Support\Modules\ModuleRegistry;
use App\Support\Reports\ReportCatalog;
use App\Support\Settings\SettingCatalog;
use Closure;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorReport;
use Modules\Tracking\Models\ProposalReviewer;
use Modules\Tracking\Models\RiskLibrary;

/**
 * Every page the Tracking Desk can open, with the rule that decides who may.
 *
 * The sidebar, the Ask bar's "Go to" results and the avatar menu all read
 * this one list, so a page and its permission check are written once. Order
 * and groups follow the old sidebar; `module` names the unread-notification
 * module whose count the sidebar shows beside the link.
 */
final class Destinations
{
    /**
     * Sidebar group keys in display order (labels: navigation.group_*).
     *
     * @var list<string>
     */
    public const array Groups = ['overview', 'workspace', 'strategy_planning', 'monitoring_evaluation', 'funding_finance', 'people', 'recruitment', 'administration', 'you'];

    /**
     * Pages reached from the top bar instead of the sidebar: the inbox,
     * notification preferences and rules from the bell's panel (not the
     * avatar menu). The Ask bar still finds them.
     *
     * @var list<string>
     */
    private const array OutsideSidebar = ['notifications.index', 'notification-settings.edit', ...self::ReportTrackerRegisters];

    /**
     * Report pages whose records are reached from the Report Tracker: a target
     * report (reports.show), a monthly report, a donor report and the Donor
     * report builder light up the Report Tracker link. None of the three
     * lists exists any more (2026-12-07).
     *
     * @var list<string>
     */
    private const array ReportTrackerRegisters = ['reports.index', 'monthly-reports.index', 'donor-reports.index'];

    /**
     * The pages the phone's bottom bar offers (under 640px), most wanted first: the bar shows the
     * first four of these the viewer may open, then "More". Change the bar by editing this one list.
     *
     * @var list<string>
     */
    public const array PhoneShortcuts = ['dashboard', 'tasks.index', 'calendar.index', 'security.edit', 'centers.index', 'active-reports.index'];

    /**
     * Shortcuts the bottom bar names differently from the sidebar: route => translation key.
     *
     * @var array<string, string>
     */
    private const array PhoneLabels = ['security.edit' => 'navigation.phone_settings'];

    /**
     * The monthly and donor report lists were removed (user, 2026-12-07): their
     * routes only redirect into the Report Tracker. They stay destinations so
     * the desk pieces built on them (the Donor reports card, the To validate
     * and Donor report duties panels) keep their permission rule, but no list
     * offers them: not the sidebar, the Ask bar, page buttons or desk tabs.
     *
     * @var list<string>
     */
    private const array TrackerOnly = ['monthly-reports.index', 'donor-reports.index'];

    /**
     * A link whose badge also counts other modules' unread notifications:
     * the Report Tracker answers for the report pages it fronts.
     *
     * @var array<string, list<string>>
     */
    private const array BadgeModules = ['reports' => ['reports', 'monthly-reports', 'donor-reports']];

    /**
     * Sidebar group => its heading's translation key.
     *
     * @var array<string, string>
     */
    private const array GroupLabels = [
        'overview' => 'navigation.group_overview',
        'strategy_planning' => 'navigation.group_strategy_planning',
        'monitoring_evaluation' => 'navigation.group_monitoring_evaluation',
        'funding_finance' => 'navigation.group_funding_finance',
        'people' => 'navigation.group_people',
        'recruitment' => 'navigation.group_recruitment',
        'workspace' => 'navigation.group_workspace',
        'administration' => 'navigation.group_administration',
        'you' => 'navigation.group_you',
    ];

    /**
     * The icon each collapsible sidebar group shows on its own row: the Lucide line icons imported
     * through `php artisan flux:icon` and kept as resources/views/flux/icon/nav-*.blade.php (the
     * nav- prefix keeps them from replacing the Heroicons of the same name used across the site).
     */
    private const array GroupIcons = [
        'overview' => 'nav-layout-dashboard',
        'strategy_planning' => 'nav-target',
        'monitoring_evaluation' => 'nav-chart-line',
        'funding_finance' => 'nav-wallet',
        'people' => 'nav-users',
        'recruitment' => 'nav-briefcase-business',
        'workspace' => 'nav-list-checks',
        'administration' => 'nav-settings',
        'you' => 'nav-circle-user',
    ];

    /**
     * Every destination the given user may open, in display order. The
     * tracker-only report lists are left out (TrackerOnly).
     *
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}>
     */
    public function for(User $user, ?string $group = null): array
    {
        return $this->offered[$this->memoKey($user).'|'.app()->getLocale().'|'.($group ?? '*')] ??= $this->offeredTo($user, $group);
    }

    /**
     * The bottom bar's shortcuts for this viewer: the first four of PhoneShortcuts they may open.
     *
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}>
     */
    public function phoneShortcutsFor(User $user): array
    {
        $offered = collect($this->for($user))->keyBy('route');

        return array_values(collect(self::PhoneShortcuts)
            ->map(fn (string $route): ?array => $offered->get($route))
            ->filter()
            ->take(4)
            ->map(fn (array $shortcut): array => isset(self::PhoneLabels[$shortcut['route']])
                ? [...$shortcut, 'label' => (string) __(self::PhoneLabels[$shortcut['route']])]
                : $shortcut)
            ->all());
    }

    /**
     * The viewer's destinations per access, language and group, kept for the
     * request: the sidebar, the top bar, the Ask index, the buttons and Quick
     * access each ask for the same list (ten times and more per Desk). Labels
     * are translated, so the language is part of the key.
     *
     * @var array<string, list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}>>
     */
    private array $offered = [];

    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}>
     */
    private function offeredTo(User $user, ?string $group): array
    {
        $destinations = [];

        foreach ($this->all() as $destination) {
            if ($group !== null && $destination['group'] !== $group) {
                continue;
            }

            if (in_array($destination['route'], self::TrackerOnly, true)) {
                continue;
            }

            if (! $this->opens($user, $destination)) {
                continue;
            }

            $destinations[] = [
                'route' => $destination['route'],
                'label' => __($destination['label']),
                'icon' => $destination['icon'],
                'hero' => $destination['hero'],
                'group' => $destination['group'],
                'module' => $destination['module'],
            ];
        }

        return $destinations;
    }

    /**
     * The destination behind a route, whoever may open it; null for a route
     * that is not a destination.
     *
     * @return array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}|null
     */
    public function find(string $route): ?array
    {
        foreach ($this->all() as $destination) {
            if ($destination['route'] === $route) {
                return [
                    'route' => $destination['route'],
                    'label' => __($destination['label']),
                    'icon' => $destination['icon'],
                    'hero' => $destination['hero'],
                    'group' => $destination['group'],
                    'module' => $destination['module'],
                ];
            }
        }

        return null;
    }

    /**
     * Whether the user may open the destination behind a route: the one rule
     * the sidebar, the Ask bar and the Desk's page cards and buttons all read.
     */
    public function allows(User $user, string $route): bool
    {
        foreach ($this->all() as $destination) {
            if ($destination['route'] === $route) {
                return $this->opens($user, $destination);
            }
        }

        return false;
    }

    /**
     * An administrator opens every page, role-tied ones included, except a
     * page whose own gate holds administrators to it too: the risk library
     * belongs to the MEAL Manager slot holder alone (D-61), and its route
     * answered an administrator 403 while the sidebar and Desk offered it.
     *
     * @param  array{route: string, allows: Closure(User): bool, bindsAdministrators: bool}  $destination
     */
    private function opens(User $user, array $destination): bool
    {
        return $this->opened[$this->memoKey($user)][$destination['route']] ??= ($destination['allows'])($user) || ($user->isAdministrator() && ! $destination['bindsAdministrators']);
    }

    /**
     * Each destination's answer per viewer, kept for the request: the sidebar,
     * the Desk and its page cards ask the same question many times, and some
     * rules read the database (the HR recruitment pages ask whether the viewer
     * takes part in any application, interview or offer).
     *
     * @var array<string, array<string, bool>>
     */
    private array $opened = [];

    /**
     * Who is asking, as their access stands now: a role given or taken a
     * permission in the same request reads afresh (AccessFingerprint, shared
     * with Panels and Shortcuts).
     */
    private function memoKey(User $user): string
    {
        return AccessFingerprint::of($user);
    }

    /**
     * The notification modules a sidebar link's badge counts: its own, or its
     * family (the Report Tracker counts the report pages it fronts).
     *
     * @return list<string>
     */
    public static function badgeModulesOf(?string $module): array
    {
        return $module === null ? [] : (self::BadgeModules[$module] ?? [$module]);
    }

    /**
     * A route as a short, selector-safe slug for Desk item ids: dots become
     * dashes and a register's ".index" is dropped (admin.evidence-types.index
     * is "admin-evidence-types").
     */
    public static function slugOf(string $route): string
    {
        return str_replace('.', '-', str_ends_with($route, '.index') ? substr($route, 0, -strlen('.index')) : $route);
    }

    /**
     * Every destination route, in display order, whoever may open it.
     *
     * @return list<string>
     */
    public function routes(): array
    {
        return array_column($this->all(), 'route');
    }

    /**
     * The sidebar: the user's destinations grouped, empty groups left out.
     *
     * @return list<array{group: string, label: string, icon: string, items: list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null}>}>
     */
    public function sidebarFor(User $user): array
    {
        $byGroup = collect($this->for($user))->reject(fn (array $page): bool => in_array($page['route'], self::OutsideSidebar, true) || isset($this->folded()[$page['route']]))->groupBy('group');
        $groups = [];

        foreach (self::Groups as $group) {
            if (! $byGroup->has($group)) {
                continue;
            }

            $groups[] = [
                'group' => $group,
                'label' => __(self::GroupLabels[$group]),
                'icon' => self::GroupIcons[$group],
                'items' => array_values($byGroup->get($group)->all()),
            ];
        }

        return $groups;
    }

    /**
     * The sidebar link the given route lights up, with its group's heading.
     *
     * A register's own sub-pages (tasks.show…) light up their register's
     * link, unless the page has a link of its own.
     *
     * @return array{route: string, label: string, group: string, group_label: string}|null
     */
    public function currentFor(User $user, string $routeName): ?array
    {
        $routeName = $this->folded()[$routeName] ?? $routeName;

        $links = collect($this->sidebarFor($user))
            ->flatMap(fn (array $group): array => array_map(fn (array $item): array => [
                'route' => $item['route'],
                'label' => $item['label'],
                'group' => $group['group'],
                'group_label' => $group['label'],
            ], $group['items']));

        return $links->firstWhere('route', $routeName)
            ?? $links->first(fn (array $link): bool => $link['route'] !== 'dashboard'
                && str_ends_with($link['route'], '.index')
                && str_starts_with($routeName, Str::beforeLast($link['route'], '.index').'.'))
            ?? (collect(self::ReportTrackerRegisters)->contains(fn (string $register): bool => str_starts_with($routeName, Str::beforeLast($register, '.index').'.'))
                ? $links->firstWhere('route', 'active-reports.index')
                : null);
    }

    /**
     * Pages reached through another page's sidebar link instead of their own
     * (the HR statistics pages share one link): route => that link's route.
     * They stay destinations, so the Ask bar and the Desk still offer them.
     *
     * @return array<string, string>
     */
    private function folded(): array
    {
        return $this->folded ??= array_filter(array_column($this->all(), 'under', 'route'));
    }

    /**
     * @var array<string, string>|null
     */
    private ?array $folded = null;

    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    private function all(): array
    {
        return $this->table ??= $this->table();
    }

    /**
     * @var list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>|null
     */
    private ?array $table = null;

    /**
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, module: string|null, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    private function table(): array
    {
        $can = fn (string $ability): Closure => fn (User $user): bool => $user->can($ability);
        $everyone = fn (): bool => true;
        $page = fn (string $route, string $label, string $icon, string $hero, string $group, Closure $allows, ?string $module = null, bool $bindsAdministrators = false, ?string $under = null): array => [
            'route' => $route,
            'label' => $label,
            'icon' => $icon,
            'hero' => $hero,
            'group' => $group,
            'module' => $module,
            'allows' => $allows,
            'bindsAdministrators' => $bindsAdministrators,
            'under' => $under,
        ];

        return [
            $page('dashboard', 'desk.your_desk', 'grid', 'nav-layout-dashboard', 'overview', $everyone),
            $page('waiting.index', 'titles.waiting', 'flag', 'nav-inbox', 'overview', $everyone),
            $page('reviews.index', 'common.my_reviews', 'file', 'nav-file-check', 'overview', $this->hasReviews(...)),
            // The reports place: listed only for someone with a card, administrators included (a card's rule is its page's own).
            $page('system-reports.index', 'reports_hub.title', 'chart', 'nav-file-chart-column', 'overview', fn (User $user): bool => app(ReportCatalog::class)->for($user) !== [], bindsAdministrators: true),

            $page('strategies.index', 'common.strategies', 'chart', 'nav-lightbulb', 'strategy_planning', $can('strategies.view'), 'strategies'),
            $page('programs.index', 'common.programs', 'folder', 'nav-layers', 'strategy_planning', $can('programs.view'), 'programs'),
            $page('annual-plans.index', 'common.annual_plans', 'cal', 'nav-calendar-range', 'strategy_planning', $can('annual-plans.view'), 'annual-plans'),

            $page('results.index', 'common.results_framework', 'chart', 'nav-network', 'monitoring_evaluation', $can('results.view'), 'results'),
            $page('indicator-library.index', 'navigation.indicator_library', 'chart', 'nav-library-big', 'monitoring_evaluation', $can('indicator-library.view'), 'indicator-library'),
            $page('active-reports.index', 'navigation.active_reports', 'file', 'nav-file-check', 'monitoring_evaluation', $can('reports.view'), 'reports'),
            // The Monthly Matrix is a card of the reports place (hub navigation D6): its link folds under Reports.
            $page('reports.monthly-matrix', 'navigation.monthly_matrix', 'table', 'nav-table', 'monitoring_evaluation', $can('reports.combined'), under: 'system-reports.index'),
            $page('monthly-reports.index', 'navigation.monthly_reports', 'cal', 'nav-calendar-check', 'monitoring_evaluation', $can('reports.view'), 'monthly-reports'),
            $page('report-templates.index', 'navigation.report_templates', 'file', 'nav-clipboard-list', 'monitoring_evaluation', $can('report-templates.view'), 'report-templates'),
            $page('report-templates.library.index', 'navigation.library', 'file', 'nav-book-open', 'monitoring_evaluation', $can('report-templates.library')),
            // Its address opens the Report Tracker's Donor view, so the Tracker's own rule comes first.
            $page('donor-reports.index', 'navigation.donor_reports', 'file', 'nav-file-text', 'monitoring_evaluation', fn (User $user): bool => $user->can('reports.view') && $user->can('viewAny', DonorReport::class), 'donor-reports'),

            $page('donors.index', 'common.donors', 'users', 'nav-hand-heart', 'funding_finance', $can('donors.view'), 'donors'),
            $page('proposals.index', 'common.proposals', 'file', 'nav-file-pen', 'funding_finance', $can('proposals.view'), 'proposals'),
            // Every physical center the user may see (spec 2026-12-09, revised 2026-12-10);
            // its module lets a center's notifications and ending deadline mark the link.
            // HR's facts on the centers join it for centers.view holders (hub-nav D20).
            $page('centers.index', 'common.centers', 'pin', 'nav-map-pin', 'funding_finance', $can('open-centers'), 'locations'),
            $page('funding-agreements.index', 'common.funding_agreements', 'coins', 'nav-handshake', 'funding_finance', $can('funding-agreements.view'), 'funding-agreements'),
            $page('transfers.index', 'common.transfers', 'coins', 'nav-arrow-left-right', 'funding_finance', $can('transfers.view'), 'transfers'),
            $page('admin.accounts.index', 'common.accounts', 'coins', 'nav-landmark', 'funding_finance', $can('accounts.view'), 'accounts'),

            $page('tasks.index', 'common.tasks', 'check', 'nav-square-check-big', 'workspace', $can('tasks.view'), 'tasks'),
            $page('calendar.index', 'common.calendar', 'cal', 'nav-calendar', 'workspace', $can('calendar.view')),
            $page('notifications.index', 'desk.notifications', 'bell', 'nav-bell', 'overview', $everyone),

            $page('admin.users.index', 'navigation.user_directory', 'users', 'nav-users', 'administration', fn (User $user): bool => $user->can('viewAny', User::class), 'access-management'),
            $page('activity.index', 'navigation.activity_log', 'undo', 'nav-file-clock', 'administration', $can('open-activity-log')),
            $page('admin.cities.index', 'common.cities', 'map', 'nav-map-pin', 'administration', $can('open-cities')),
            // The one Settings place (hub navigation D21): listed only for someone with a card, administrators included.
            $page('organisation-settings.index', 'settings_hub.title', 'grid', 'nav-settings', 'administration', fn (User $user): bool => app(SettingCatalog::class)->hasAny($user), bindsAdministrators: true),
            // Tracking's settings pages are cards of the Settings place (D21): folded under its item, still destinations.
            $page('admin.sectors.index', 'navigation.sectors', 'grid', 'nav-tags', 'administration', $can('sectors.view'), under: 'organisation-settings.index'),
            $page('admin.risk-library.index', 'navigation.risk_library', 'info', 'nav-siren', 'administration', fn (User $user): bool => $user->can('viewAny', RiskLibrary::class), bindsAdministrators: true, under: 'organisation-settings.index'),
            $page('admin.evidence-types.index', 'navigation.evidence_types', 'file', 'nav-paperclip', 'administration', $can('evidence-types.manage'), under: 'organisation-settings.index'),
            $page('admin.narrative-questions.index', 'navigation.narrative_questions', 'info', 'nav-message-circle-question-mark', 'administration', $can('narrative-questions.manage'), under: 'organisation-settings.index'),

            $page('security.edit', 'common.security', 'lock', 'nav-shield-check', 'you', $everyone),
            $page('notification-settings.edit', 'desk.my_notifications', 'bell', 'nav-bell-ring', 'you', $everyone),

            /* Each module's pages (ModuleRegistry, e.g. the HR pages): only the ones whose route exists, each behind its own permission, in the group it names (after that group's own pages). */
            ...array_map(fn (array $module): array => $page($module['route'], $module['label'], $module['icon'], $module['hero'], $module['group'], $module['allows'], bindsAdministrators: $module['bindsAdministrators'], under: $module['under']), $this->modulePages()),
        ];
    }

    /**
     * The pages every module registered (ModuleRegistry::addDestinations), in registration order.
     *
     * @return list<array{route: string, label: string, icon: string, hero: string, group: string, allows: Closure(User): bool, bindsAdministrators: bool, under: string|null}>
     */
    private function modulePages(): array
    {
        return array_merge(...array_map(fn (DestinationSource $source): array => $source->pages(), app(ModuleRegistry::class)->destinationSources()));
    }

    /**
     * Someone named as a reviewer on any proposal has a My reviews page.
     */
    private function hasReviews(User $user): bool
    {
        /* Read once per person per request: the sidebar, Ask, cards and tabs all ask (it ran 18 times per Desk). */
        return $user->employee_id !== null
            && once(fn (): bool => ProposalReviewer::query()->forEmployee((int) $user->employee_id)->exists());
    }
}
