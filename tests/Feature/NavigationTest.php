<?php

use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Modules\Core\Models\User;
use Modules\Tracking\Models\DonorReport;

/**
 * The pages a user's sidebar lists, in order.
 *
 * @return list<string>
 */
function deskPageRoutes(User $user): array
{
    return array_column(app(Destinations::class)->for($user), 'route');
}

test('every page renders the sidebar and the top bar with its tools', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-nav', false)
        ->assertSee('data-desk-top-bar', false)
        ->assertSee('data-desk-ask', false)
        ->assertSee('data-notification-bell', false)
        ->assertSee('data-user-menu', false);
});

test('the phone bottom bar offers up to four shortcuts the viewer may open around the raised New button', function () {
    $user = User::factory()->role('Team Member')->create();
    $expected = array_column(app(Destinations::class)->phoneShortcutsFor($user), 'route');

    expect($expected)->toBe(['dashboard', 'tasks.index', 'calendar.index', 'security.edit']);

    $response = $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-phone-bar', false)
        ->assertSee(__('navigation.phone_settings'))
        ->assertSee('data-phone-link="dashboard"', false);

    foreach ($expected as $route) {
        $response->assertSee('data-phone-link="'.$route.'"', false);
    }
});

test('the top bar has no panels button, as hc-hr\'s header: the home screen\'s Customise does that job', function () {
    $this->actingAs(User::factory()->role('General Manager')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-panels-trigger', false);
});

test('the profile menu links to the viewer\'s own notification preferences and leaves the rules to the bell', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $menu = $xpath->query('//*[@data-user-menu]//*[@role="menu"]')->item(0);
    $links = array_map(fn (DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('.//a[@role="menuitem"]', $menu)));
    $item = $xpath->query('.//a[@data-test="notification-settings-menu-item"]', $menu)->item(0);

    expect($links)->toBe([route('security.edit'), route('notification-settings.edit')])
        ->and(trim($item->textContent))->toBe(__('desk.my_notifications'));
});

test('the profile menu hides notification preferences while two-factor enrolment is pending', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    config(['access-control.two_factor' => ['enforced' => true, 'required_roles' => ['Super Admin']]]);

    $this->actingAs(User::factory()->role('Super Admin')->create(['email' => '']))
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertSee('data-test="security-menu-item"', false)
        ->assertDontSee('data-test="notification-settings-menu-item"', false);
});

test('a Super Admin sidebar lists every page in groups named by the work, the Desk first and their own work second', function () {
    $groups = app(Destinations::class)->sidebarFor(User::factory()->role('Super Admin')->create());
    $routesOf = fn (string $group): array => array_column(collect($groups)->firstWhere('group', $group)['items'], 'route');

    expect(array_column($groups, 'group'))->toBe(['overview', 'workspace', 'strategy_planning', 'monitoring_evaluation', 'funding_finance', 'people', 'recruitment', 'administration', 'you'])
        ->and($groups[0]['items'][0]['route'])->toBe('dashboard')
        ->and($routesOf('administration'))->toContain('admin.users.index', 'activity.index', 'admin.cities.index')
        ->and($routesOf('monitoring_evaluation'))->toContain('report-templates.index', 'results.index')
        ->not->toContain('indicators.index', 'targets.index');
});

test('HR pages sit in groups named by the work, leave management with the people, and no hr_ group remains', function () {
    $groups = app(Destinations::class)->sidebarFor(User::factory()->role('Super Admin')->create());
    $routesOf = fn (string $group): array => array_column(collect($groups)->firstWhere('group', $group)['items'], 'route');

    expect($routesOf('people'))->toBe(['hr.employees.index', 'hr.contracts.index', 'hr.positions.index', 'hr.positions.team', 'hr.badges.index', 'hr.leave.team', 'hr.leave.balances', 'hr.leave.holidays'])
        ->and($routesOf('recruitment'))->toContain('hr.recruitment.requests.index', 'hr.recruitment.campaigns.index', 'hr.recruitment.applicants.index')
        ->and($routesOf('workspace'))->toContain('tasks.index', 'calendar.index', 'hr.checklists.index', 'hr.news.index')
        ->and($routesOf('workspace'))->not->toContain('hr.leave.team-calendar')
        ->and($routesOf('administration'))->toContain('activity.index', 'organisation-settings.index')
        ->and($routesOf('administration'))->not->toContain('hr.settings.index')
        ->and(array_filter(Destinations::Groups, fn (string $group): bool => str_starts_with($group, 'hr_')))->toBe([]);
});

test('the policies page sits with the viewer\'s own work for HR and the general manager only, as the page itself allows', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $destinations = app(Destinations::class);
    $workspaceOf = fn (User $user): array => array_column(collect($destinations->sidebarFor($user))->firstWhere('group', 'workspace')['items'] ?? [], 'route');

    foreach (['HR-SYR', 'HR-ALP', 'general-manager'] as $role) {
        $user = User::factory()->role($role)->create();

        expect($workspaceOf($user))->toContain('hr.policies.index');
        $this->actingAs($user)->get(route('hr.policies.index'))->assertOk();
    }

    foreach (['manager', 'employee'] as $role) {
        $user = User::factory()->role($role)->create();

        expect($workspaceOf($user))->not->toContain('hr.policies.index');
        $this->actingAs($user)->get(route('hr.policies.index'))->assertForbidden();
    }

    app()->setLocale('ar');

    expect($destinations->find('hr.policies.index')['label'])->toBe('السياسات');
});

test('the people and recruitment groups carry the hub\'s own headings', function () {
    $groups = collect(app(Destinations::class)->sidebarFor(User::factory()->role('Super Admin')->create()))->pluck('label', 'group');

    expect($groups['people'])->toBe(__('navigation.group_people'))->not->toBe('navigation.group_people')
        ->and($groups['recruitment'])->toBe(__('navigation.group_recruitment'))->not->toBe('navigation.group_recruitment');
});

test('the notifications inbox belongs to the overview and stays out of the sidebar', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $links = collect($destinations->sidebarFor($user))->flatMap(fn (array $group): array => array_column($group['items'], 'route'));

    expect($destinations->find('notifications.index')['group'])->toBe('overview')
        ->and($links)->not->toContain('notifications.index');
});

test('no page a viewer may open falls out of the sidebar, whatever their role', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $destinations = app(Destinations::class);
    $reachedElsewhere = ['notifications.index', 'notification-settings.edit', 'admin.notification-settings.edit', 'reports.index', 'monthly-reports.index', 'donor-reports.index', 'hr.statistics.general', 'hr.statistics.contracts', 'hr.statistics.salaries', 'hr.activity.index', 'hr.attendance.upload', 'hr.leave.team-calendar', 'hr.reports.leaving-reasons', 'hr.reports.recruitment-funnel', 'hr.reports.leave', 'hr.reports.vacancies', 'hr.reports.training', 'hr.reports.profile-completeness', 'hr.analytics.index', 'reports.monthly-matrix', 'media-requests.stats',
        // Settings pages are cards of the one Settings place (hub-nav D21), folded under its item.
        'admin.sectors.index', 'admin.risk-library.index', 'admin.evidence-types.index', 'admin.narrative-questions.index', 'hr.settings.index'];

    foreach ($destinations->routes() as $route) {
        expect(Destinations::Groups)->toContain($destinations->find($route)['group']);
    }

    foreach ([...array_keys(config('access-control.role_baselines')), 'Super Admin', 'HR-SYR', 'manager', 'employee'] as $role) {
        $user = User::factory()->role($role)->create();
        $expected = array_values(array_diff(deskPageRoutes($user), $reachedElsewhere));
        $linked = collect($destinations->sidebarFor($user))->flatMap(fn (array $group): array => array_column($group['items'], 'route'))->all();

        sort($expected);
        sort($linked);

        expect($linked)->toBe($expected, $role);
    }
});

test('the team calendar has no sidebar link of its own, stays a destination and lights the Calendar link', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);

    expect($destinations->allows($user, 'hr.leave.team-calendar'))->toBeTrue()
        ->and($destinations->currentFor($user, 'hr.leave.team-calendar')['route'])->toBe('calendar.index')
        ->and($destinations->find('calendar.index')['label'])->toBe(__('common.calendar'));
});

test('HR statistics pages highlight the Reports item, where Staff analytics sits, and stay open to the Ask bar', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $links = collect($destinations->sidebarFor($user))->flatMap(fn (array $group): array => array_column($group['items'], 'route'));

    expect($links)->toContain('system-reports.index')
        ->not->toContain('hr.analytics.index', 'hr.statistics.general', 'hr.statistics.contracts', 'hr.statistics.salaries')
        ->and(deskPageRoutes($user))->toContain('hr.statistics.contracts', 'hr.statistics.salaries')
        ->and($destinations->currentFor($user, 'hr.statistics.salaries'))->toMatchArray(['route' => 'system-reports.index', 'group' => 'overview', 'group_label' => __('navigation.group_overview')]);
});

test('the old HR activity log is opened from the Activity log, which keeps the one sidebar link', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $links = collect($destinations->sidebarFor($user))->flatMap(fn (array $group): array => array_column($group['items'], 'route'));

    expect($links)->toContain('activity.index')->not->toContain('hr.activity.index')
        ->and($destinations->currentFor($user, 'hr.activity.index'))->toMatchArray(['route' => 'activity.index', 'group' => 'administration']);

    $this->actingAs($user)->get(route('activity.index'))->assertOk()->assertSee(route('hr.activity.index'));
    $this->actingAs($user)->get(route('hr.activity.index'))->assertOk()->assertSee('data-activity-current-log', false);
});

test('an HR page about the viewer themself is not offered to an administrator with no employee record', function () {
    $routes = deskPageRoutes(User::factory()->role('Super Admin')->create(['employee_id' => null]));

    expect($routes)->not->toContain('hr.employees.me', 'hr.leave.index', 'hr.archives.mine');
});

test('a Team Member sidebar leaves out the pages their role cannot open', function () {
    $routes = deskPageRoutes(User::factory()->role('Team Member')->create());

    expect($routes)->toContain('dashboard', 'security.edit', 'notification-settings.edit')
        ->not->toContain('admin.users.index', 'admin.accounts.index', 'transfers.index');
});

test('the rendered sidebar links only what the role may open', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get(route('dashboard'))
        ->assertSee('data-side-link="dashboard"', false)
        ->assertDontSee('data-side-link="admin.users.index"', false)
        ->assertDontSee('data-side-link="admin.accounts.index"', false);
});

test('the donor reports list is Report Tracker only: never an Ask page, still allowed for those who may open donor reports', function () {
    $employeeId = insertHrEmployee();
    $responsible = User::factory()->role('Team Member')->create(['employee_id' => $employeeId]);
    DonorReport::factory()->create(['responsible_employee_id' => $employeeId]);
    $destinations = app(Destinations::class);

    expect(deskPageRoutes($responsible))->not->toContain('donor-reports.index', 'monthly-reports.index')
        ->and(deskPageRoutes(User::factory()->role('Financial')->create()))->not->toContain('donor-reports.index', 'reporting-duties.index')
        ->and(deskPageRoutes(User::factory()->role('MEAL')->create()))->not->toContain('donor-reports.index')
        ->and($destinations->allows($responsible, 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('Financial')->create(), 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('MEAL')->create(), 'donor-reports.index'))->toBeTrue()
        ->and($destinations->allows(User::factory()->role('Team Member')->create(), 'donor-reports.index'))->toBeFalse();

    // Its address opens the Report Tracker: a responsible who may not open the Tracker is not offered it.
    $withoutTrackerId = insertHrEmployee();
    $withoutTracker = User::factory()->create(['employee_id' => $withoutTrackerId]);
    DonorReport::factory()->create(['responsible_employee_id' => $withoutTrackerId]);

    expect($withoutTracker->can('viewAny', DonorReport::class))->toBeTrue()
        ->and($destinations->allows($withoutTracker, 'donor-reports.index'))->toBeFalse();
});

test('the old My Reporting Duties address leads to My reporting duties in the Report Tracker', function () {
    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get('/reporting-duties')
        ->assertRedirect(route('active-reports.index', ['kind' => 'duties']));
});

test('the retired indicator and target addresses permanently redirect to the framework', function (string $routeName) {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route($routeName))
        ->assertStatus(301)
        ->assertRedirect(route('results.index'));
})->with(['indicators.index', 'targets.index']);

test('the Report Tracker fronts the monthly and donor report lists: no sidebar links of their own, the builder is a button', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $groups = collect($destinations->sidebarFor($user))->keyBy('group');
    $items = collect($groups->get('monitoring_evaluation')['items'])->keyBy('route');

    expect($items->get('active-reports.index')['label'])->toBe('Report Tracker')
        ->and($items->keys()->all())->not->toContain('reports.monthly-matrix', 'reports.index', 'monthly-reports.index', 'donor-reports.index', 'donor-reports.compose')
        ->and(deskPageRoutes($user))->toContain('active-reports.index')->not->toContain('monthly-reports.index', 'donor-reports.index', 'reports.index', 'donor-reports.compose')
        ->and($destinations->allows($user, 'monthly-reports.index'))->toBeTrue()
        ->and($destinations->allows($user, 'donor-reports.index'))->toBeTrue()
        ->and($destinations->currentFor($user, 'reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'monthly-reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'donor-reports.show')['route'])->toBe('active-reports.index')
        ->and($destinations->currentFor($user, 'donor-reports.compose')['route'])->toBe('active-reports.index');
});

test('the Report Tracker badge counts report, monthly report and donor report notifications', function () {
    expect(Destinations::badgeModulesOf('reports'))->toBe(['reports', 'monthly-reports', 'donor-reports'])
        ->and(Destinations::badgeModulesOf('tasks'))->toBe(['tasks'])
        ->and(Destinations::badgeModulesOf(null))->toBe([]);

    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-side-module="reports,monthly-reports,donor-reports"', false);
});

test('funding pages follow the module permissions of each role', function () {
    $funding = ['donors.index', 'proposals.index', 'funding-agreements.index', 'transfers.index'];

    expect(deskPageRoutes(User::factory()->role('Financial')->create()))->toContain(...$funding)
        ->and(deskPageRoutes(User::factory()->role('Financial')->create()))->toContain('admin.accounts.index')
        ->and(deskPageRoutes(User::factory()->role('Public Relations Manager')->create()))->toContain('donors.index', 'proposals.index', 'funding-agreements.index')->not->toContain('transfers.index')
        ->and(array_intersect(deskPageRoutes(User::factory()->role('Team Member')->create()), $funding))->toBe([]);
});

test('every destination is a registered route', function () {
    foreach (deskPageRoutes(User::factory()->role('Super Admin')->create()) as $route) {
        expect(Route::has($route))->toBeTrue($route);
    }
});

test('the top bar links to the user guideline and the bug report form, both in a new tab', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $guideline = $xpath->query('//*[@data-desk-top-bar]//a[@data-guideline]');
    $report = $xpath->query('//a[@data-report-bug]');

    expect($guideline)->toHaveCount(1)
        ->and($guideline->item(0)->getAttribute('target'))->toBe('_blank')
        ->and($report)->toHaveCount(1)
        ->and($report->item(0)->getAttribute('href'))->toBe('https://forms.gle/5QfGGarkeejAe3HS6')
        ->and($report->item(0)->getAttribute('target'))->toBe('_blank')
        ->and($report->item(0)->getAttribute('rel'))->toContain('noopener');
});

test('the logo link keeps a single accessible name while the light and dark logos swap', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));
    $logo = $xpath->query('//a[@data-desk-logo]');

    expect($logo)->toHaveCount(1)
        ->and($logo->item(0)->getAttribute('aria-label'))->toBe(__('desk.logo_label'))
        ->and($logo->item(0)->getAttribute('href'))->toBe(route('dashboard'));
});

test('the current page is the sidebar link it lights up, a register lighting up for its own sub-pages', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);

    expect($destinations->currentFor($user, 'dashboard'))->toMatchArray(['route' => 'dashboard', 'group' => 'overview'])
        ->and($destinations->currentFor($user, 'tasks.show'))->toMatchArray(['route' => 'tasks.index', 'group' => 'workspace', 'group_label' => __('navigation.group_workspace')])
        ->and($destinations->currentFor($user, 'reports.monthly-matrix')['route'])->toBe('system-reports.index')
        ->and($destinations->currentFor($user, 'notifications.index'))->toBeNull();
});

test('the top bar carries no breadcrumb, as in hc-hr\'s header: the sidebar shows where you are', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('tasks.index'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    expect($xpath->query('//*[@data-desk-top-bar]//nav[@data-top-where]'))->toHaveCount(0);
});

test('the help menu holds the guideline and the bug report behind one button, and the tour as a row on a phone', function () {
    $html = $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))->assertOk()->getContent();
    $xpath = new DOMXPath(tap(new DOMDocument, fn (DOMDocument $document) => $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING)));

    $menu = $xpath->query('//*[@data-desk-top-bar]//*[@data-help-menu]')->item(0);

    expect($xpath->query('.//button[@data-help-trigger]', $menu)->item(0)->getAttribute('aria-haspopup'))->toBe('menu')
        ->and($xpath->query('.//*[@role="menu"]//*[@data-test="tour-start-menu-item"]', $menu))->toHaveCount(1)
        ->and($xpath->query('.//*[@role="menu"]//a[@data-guideline]', $menu))->toHaveCount(1)
        ->and($xpath->query('.//*[@role="menu"]//a[@data-report-bug]', $menu))->toHaveCount(1)
        // hc-hr's in-app feedback to the IT team, from any page (the page comes along as where it was sent from).
        ->and($xpath->query('.//*[@role="menu"]//a[@data-send-feedback]', $menu)->item(0)?->getAttribute('href'))->toBe(route('hr.feedback.index'));
});

test('the top bar stands in the order of hc-hr\'s header', function () {
    $user = User::factory()->role('Team Member')->create();
    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    $bar = Str::betweenFirst($html, 'data-desk-top-bar', '</header>');

    $places = array_map(fn (string $mark) => strpos($bar, $mark), [
        'data-desk-ask',
        'data-locale-toggle',
        'data-help-trigger',
        'data-test="tour-start-button"',
        'data-testid="chat-header-button"',
        'data-notification-bell',
        'data-user-menu-trigger',
    ]);
    $inOrder = $places;
    sort($inOrder);

    expect($places)->not->toContain(false)->toBe($inOrder)
        ->and($bar)->toMatch('/name="locale" value="ar"[^>]*>\s*AR\s*</');
});

test('the avatar in the top bar carries the presence dot of someone who is here now', function () {
    $dot = 'data-presence="online"';
    $bar = fn (User $user) => Str::betweenFirst($this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent(), 'data-desk-top-bar', '</header>');

    // A system account is nobody's: no employee, no dot.
    expect($bar(User::factory()->role('Team Member')->create()))->toContain($dot)
        ->and($bar(User::factory()->role('Super Admin')->create(['employee_id' => null, 'is_system' => true])))->not->toContain($dot);
});

test('the risk register is no longer in the sidebar, and the risk library is only for the MEAL Manager slot holder', function () {
    $general = User::factory()->role('General Manager')->create();

    expect(deskPageRoutes($general))->not->toContain('risks.index')
        ->and(deskPageRoutes($general))->not->toContain('admin.risk-library.index')
        ->and(deskPageRoutes(mealManager()))->toContain('admin.risk-library.index');
});

test('a super admin outside the MEAL Manager slot is not offered the risk library its route refuses', function () {
    $admin = User::factory()->role('Super Admin')->create();

    $this->actingAs($admin)->get(route('admin.risk-library.index'))->assertForbidden();

    expect(deskPageRoutes($admin))->not->toContain('admin.risk-library.index')
        ->and(app(PageCards::class)->allows($admin, 'admin.risk-library.index'))->toBeFalse()
        ->and(deskPageRoutes($admin))->toContain('admin.users.index');
});

test('the sidebar folds each area into its heading, as hc-hr does, and keeps the current page\'s area open', function () {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('centers.index'))
        ->assertDontSee('data-side-group-toggle="funding_finance"', false)
        ->assertSee('data-nav-area="funding_finance"', false)
        ->assertDontSee('data-side-group-toggle="my-space"', false)
        ->assertSee('x-data="{ open: $store.hcNav.isOpen(', false)
        ->assertSee('data-side-link="centers.index"', false)
        // The rail's look is a class on <html>, there before the first paint; set here by Alpine it came late and the labels flashed on a refresh.
        ->assertDontSee("'sidebar-rail': rail()", false);
});

test('a refresh draws the sidebar as it was left: open groups and pinned pages are there before the scripts', function () {
    $user = User::factory()->role('Super Admin')->create();
    $user->forceFill(['nav_pins' => ['centers.index']])->save();

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    $afterNav = Str::between($html, 'data-side-nav', 'data-side-scrim');

    expect(substr_count($html, '<li class="group/item relative" data-side-pin-drawn>'))->toBe(1)
        ->and($afterNav)->toContain("localStorage.getItem('hc-nav-groups')")
        ->toContain("sessionStorage.getItem('hc-nav-scroll')");
});

test('settings is a button at the sidebar\'s foot that opens its pages in a menu, and only for someone who has any', function () {
    $html = $this->actingAs(User::factory()->role('Super Admin')->create())->get(route('centers.index'))->assertOk()->getContent();

    expect($html)->not->toContain('data-nav-area="administration"');
    expect(Str::between($html, 'id="side-settings-menu"', 'data-side-scrim'))
        ->toContain('data-side-link="admin.users.index"')
        ->toContain('data-side-link="activity.index"')
        ->not->toContain('data-side-link="centers.index"');

    $plain = User::factory()->withoutEmployee()->create();
    $offersSettings = collect(app(Destinations::class)->sidebarFor($plain))->flatMap(fn (array $group): array => $group['items'])
        ->contains(fn (array $item): bool => str_starts_with($item['route'], 'admin.') || $item['route'] === 'hr.feedback.index');

    expect($offersSettings)->toBeFalse();
    $this->actingAs($plain)->get(route('dashboard'))->assertOk()->assertDontSee('data-side-settings', false);
});

test('the sidebar redraws its unread badges when the bell announces new counts', function () {
    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('tasks.index'))
        ->assertSee('x-on:notification-counts.window="syncCounts(', false)
        ->assertSee('data-side-group-modules="', false)
        ->assertSee('data-side-module="', false);
});

test('every wire:navigate link prefetches on hover unless it already names a modifier', function () {
    $html = Blade::render('<a href="/a" wire:navigate>A</a><a href="/b" wire:navigate.preserve-scroll>B</a>');

    expect($html)->toContain('href="/a" wire:navigate.hover>')
        ->toContain('href="/b" wire:navigate.preserve-scroll>')
        ->not->toContain('wire:navigate.preserve-scroll.hover');
});

test('the Checklists page is named Equipment, العهد in Arabic, at the address it always had', function (string $locale, string $name) {
    app()->setLocale($locale);

    expect(app(Destinations::class)->find('hr.checklists.index')['label'])->toBe($name)
        ->and(__('hr_checklists.titles.index'))->toBe($name)
        ->and(route('hr.checklists.index', absolute: false))->toBe('/hr/checklists');
})->with([
    'English' => ['en', 'Equipment'],
    'Arabic' => ['ar', 'العهد'],
]);

test('every page in the sidebar carries its own icon, like hc-hr', function () {
    $user = User::factory()->role('Team Member')->create();
    $html = $this->actingAs($user)->get(route('tasks.index'))->assertOk()->getContent();
    preg_match_all('/data-side-link="[^"]+".*?<\/a>/s', $html, $links);

    expect($links[0])->not->toBeEmpty()
        ->and(collect($links[0])->every(fn (string $link): bool => str_contains($link, '<svg')))->toBeTrue();
});

test('the sidebar says which role its menu belongs to, as hc-hr\'s "Acting as" line', function () {
    $user = User::factory()->role('Team Member')->create();

    $this->actingAs($user)->get(route('tasks.index'))
        ->assertOk()
        ->assertSee('data-side-role', false)
        ->assertSeeText(__('navigation.acting_as').': '.$user->primaryRole()->label());
});
