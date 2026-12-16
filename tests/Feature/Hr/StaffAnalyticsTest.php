<?php

use App\Models\Permission;
use App\Support\Desk\Destinations;
use Modules\Core\Models\User;

test('staff analytics shows exactly the cards available to the viewer', function (string $role, array $permissions, array $expected) {
    $viewer = User::factory()->role($role)->create();
    foreach ($permissions as $permission) {
        $viewer->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $page = $this->actingAs($viewer)->get('/hr/analytics');

    if ($expected === []) {
        $page->assertForbidden();

        return;
    }

    $page->assertOk()->assertSeeHtml('data-testid="staff-analytics-overview"');
    preg_match_all('/data-testid="report-card-([^"]+)"/', $page->getContent(), $matches);
    expect($matches[1])->toEqualCanonicalizing($expected);
})->with([
    'national HR' => ['HR-SYR', ['statistics.view'], ['general', 'contracts', 'salaries', 'leaving-reasons', 'recruitment-funnel', 'leave', 'vacancies', 'training', 'profile-completeness']],
    'general manager with statistics' => ['general-manager', ['statistics.view'], ['general', 'contracts']],
    'general manager with no eligible cards' => ['general-manager', [], []],
    'manager with statistics only' => ['manager', ['statistics.view', 'positions.view'], ['general', 'contracts']],
    'employee with no eligible cards' => ['employee', [], []],
]);

test('the old analytics indexes permanently redirect to staff analytics', function () {
    $this->actingAs(User::factory()->role('HR-SYR')->create());

    foreach (['hr.statistics.index', 'hr.reports.index'] as $route) {
        $this->get(route($route))->assertStatus(301)->assertRedirect(route('hr.analytics.index'));
    }
});

test('all nine detail destinations highlight the reports place, where staff analytics now sits', function () {
    $viewer = User::factory()->role('HR-SYR')->create();
    foreach (['statistics.view', 'contracts.view', 'recruitment-applicants.view', 'leaves.view-all', 'positions.view', 'employees.view'] as $permission) {
        $viewer->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $destinations = app(Destinations::class);
    foreach (['statistics.general', 'statistics.contracts', 'statistics.salaries', 'reports.leaving-reasons', 'reports.recruitment-funnel', 'reports.leave', 'reports.vacancies', 'reports.training', 'reports.profile-completeness'] as $detail) {
        expect($destinations->currentFor($viewer, 'hr.'.$detail)['route'])->toBe('system-reports.index');
    }
});
