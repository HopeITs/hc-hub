<?php

use App\Models\Permission;
use App\Support\Desk\Destinations;
use App\Support\Desk\Panels;
use App\Support\Modules\ModuleRegistry;
use App\Support\Reports\ReportCatalog;
use Modules\Core\Models\User;
use Modules\Hr\Support\Reports\HrReportCards;
use Modules\Hr\Support\Reports\StaffAnalyticsAccess;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;
use Modules\MediaRequests\Support\Reports\MediaReportCards;
use Modules\Tracking\Support\Reports\TrackingReportCards;

/*
| Hub navigation N03 (D6, D9, D10): day one of the reports place holds three
| cards, one from each module: Staff analytics (HR), the Monthly Matrix
| (Tracking) and Media statistics (Media requests). Each card is shown by the
| same rule as the page it opens, and the three sidebar lines fold under the
| Reports item.
*/

const STAFF_ANALYTICS_CARD = 'hr-staff-analytics';
const MONTHLY_MATRIX_CARD = 'tracking-monthly-matrix';
const MEDIA_STATS_CARD = 'media-stats';

/**
 * @return list<string>
 */
function reportCardKeysOf(User $user): array
{
    return array_column(app(ReportCatalog::class)->for($user), 'key');
}

/**
 * A viewer for each kind of role the cards are decided by.
 */
function cardViewer(string $kind): User
{
    return match ($kind) {
        'meal' => userWithRole('MEAL'),
        'media manager' => userWithRole('Media Manager', insertHrEmployee()),
        'hr' => tap(User::factory()->role('HR-SYR')->create(), fn (User $user) => $user->givePermissionTo(Permission::findOrCreate('statistics.view', 'web'))),
        'general manager' => userWithRole('General Manager', insertHrEmployee()),
        'employee' => userWithRole('Team Member', insertHrEmployee()),
    };
}

beforeEach(function (): void {
    app(MediaTeam::class)->flush();
});

test('each role sees the cards its pages open to, and the card link opens', function (string $kind, array $expected) {
    $viewer = cardViewer($kind);

    expect(reportCardKeysOf($viewer))->toBe($expected);

    foreach (app(ReportCatalog::class)->for($viewer) as $card) {
        $this->actingAs($viewer)->get(route($card['route']))->assertOk();
    }
})->with([
    'MEAL: the Matrix only' => ['meal', [MONTHLY_MATRIX_CARD]],
    'media manager: Media statistics only' => ['media manager', [MEDIA_STATS_CARD]],
    'national HR: Staff analytics only' => ['hr', [STAFF_ANALYTICS_CARD]],
    'employee: none' => ['employee', []],
]);

test('the general manager gets exactly what each page\'s own rule gives', function () {
    $viewer = cardViewer('general manager');

    $expected = array_values(array_filter([
        StaffAnalyticsAccess::allows($viewer) ? STAFF_ANALYTICS_CARD : null,
        $viewer->can('reports.combined') ? MONTHLY_MATRIX_CARD : null,
        $viewer->can('viewTeam', MediaRequest::class) ? MEDIA_STATS_CARD : null,
    ]));

    expect(reportCardKeysOf($viewer))->toBe($expected);
});

test('the cards come in the order Staff analytics, Monthly Matrix, Media statistics', function () {
    expect(array_map(get_class(...), app(ModuleRegistry::class)->reportCardSources()))
        ->toBe([HrReportCards::class, TrackingReportCards::class, MediaReportCards::class]);

    $viewer = userWithRole('Super Admin', insertHrEmployee());

    expect(reportCardKeysOf($viewer))->toBe([STAFF_ANALYTICS_CARD, MONTHLY_MATRIX_CARD, MEDIA_STATS_CARD]);
});

test('a card never widens access: the pages keep their own gate', function () {
    $employee = cardViewer('employee');

    foreach (['hr.analytics.index', 'reports.monthly-matrix', 'media-requests.stats'] as $route) {
        $this->actingAs($employee)->get(route($route))->assertForbidden();
    }

    $this->actingAs($employee)->get(route('system-reports.index'))
        ->assertOk()
        ->assertSee('data-testid="system-reports-empty"', false)
        ->assertDontSee('data-testid="system-report-card-', false);
});

test('the reports page shows the viewer\'s cards with their titles in both languages', function () {
    $viewer = cardViewer('meal');

    $this->actingAs($viewer)->get(route('system-reports.index'))
        ->assertOk()
        ->assertSee('data-testid="system-report-card-'.MONTHLY_MATRIX_CARD.'"', false)
        ->assertSee('href="'.route('reports.monthly-matrix').'"', false)
        ->assertSee(__('navigation.monthly_matrix'))
        ->assertDontSee('data-testid="system-report-card-'.MEDIA_STATS_CARD.'"', false);

    app()->setLocale('ar');

    $this->actingAs($viewer)->get(route('system-reports.index'))
        ->assertOk()
        ->assertSee('المصفوفة الشهرية');
});

test('the three pages leave their sidebar groups and light up the Reports item', function (string $kind, string $route) {
    $viewer = cardViewer($kind);
    $destinations = app(Destinations::class);

    $links = collect($destinations->sidebarFor($viewer))->flatMap(fn (array $group): array => array_column($group['items'], 'route'))->all();

    expect($links)->toContain('system-reports.index')
        ->and($links)->not->toContain($route)
        ->and($destinations->allows($viewer, $route))->toBeTrue()
        ->and($destinations->currentFor($viewer, $route)['route'])->toBe('system-reports.index');
})->with([
    'Monthly Matrix' => ['meal', 'reports.monthly-matrix'],
    'Media statistics' => ['media manager', 'media-requests.stats'],
    'Staff analytics' => ['hr', 'hr.analytics.index'],
]);

test('the pages stay on the Desk for a viewer who pinned them', function (string $kind, string $route) {
    $viewer = cardViewer($kind);

    expect(app(Panels::class)->itemForRoute($viewer, $route))->not->toBeNull();
})->with([
    'Monthly Matrix' => ['meal', 'reports.monthly-matrix'],
    'Media statistics' => ['media manager', 'media-requests.stats'],
    'Staff analytics' => ['hr', 'hr.analytics.index'],
]);
