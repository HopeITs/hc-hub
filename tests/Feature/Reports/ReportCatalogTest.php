<?php

use App\Support\Desk\Destinations;
use App\Support\Modules\Contracts\ReportCardSource;
use App\Support\Modules\ModuleRegistry;
use App\Support\Reports\ReportCatalog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/*
| Hub navigation N01 (D3-D5): the reports place. One catalog every module adds
| its report cards to through ModuleRegistry::addReportCards(), one card per
| report, each shown by its own rule. A card is a way in, never the gate: the
| page it opens keeps its own check. The fakes below stand for two modules.
*/

final class StaffReportCardsFake implements ReportCardSource
{
    public function heading(): string
    {
        return 'Staff module';
    }

    public function cards(): array
    {
        $allows = fn (User $user): bool => $user->can('fake-reports.staff');

        return [
            ['key' => 'staff-headcount', 'route' => 'fake-reports.staff', 'title' => 'Headcount report', 'lead' => 'Who works where.', 'icon' => 'nav-users', 'allows' => $allows],
            ['key' => 'staff-leave', 'route' => 'fake-reports.leave', 'title' => 'Leave report', 'lead' => 'Days taken and days left.', 'icon' => 'nav-calendar-check', 'allows' => $allows],
        ];
    }
}

final class FundingReportCardsFake implements ReportCardSource
{
    public function heading(): string
    {
        return 'Funding module';
    }

    public function cards(): array
    {
        return [
            ['key' => 'funding-pipeline', 'route' => 'fake-reports.funding', 'title' => 'Funding pipeline', 'lead' => 'What was promised and what arrived.', 'icon' => 'nav-wallet', 'allows' => fn (User $user): bool => in_array($user->getKey(), config('report-catalog-test.funding_viewers', []), true)],
        ];
    }
}

final class BrokenReportCardsFake implements ReportCardSource
{
    public function heading(): string
    {
        return 'Broken module';
    }

    public function cards(): array
    {
        return [
            ['key' => 'broken', 'route' => 'fake-reports.missing', 'title' => 'Broken report', 'lead' => 'Its page was never built.', 'icon' => 'nav-table', 'allows' => fn (User $user): bool => true],
        ];
    }
}

/**
 * @param  class-string<ReportCardSource>  ...$sources
 */
function registerReportCards(string ...$sources): void
{
    foreach ($sources as $source) {
        app(ModuleRegistry::class)->addReportCards($source);
    }
}

/**
 * The pages the sidebar's overview group links for a viewer.
 *
 * @return list<string>
 */
function overviewLinksOf(User $user): array
{
    return array_column(collect(app(Destinations::class)->sidebarFor($user))->firstWhere('group', 'overview')['items'] ?? [], 'route');
}

beforeEach(function (): void {
    // A registry of its own: these tests are about the catalog, so the modules' real cards (FirstReportCardsTest) stay out of them.
    $this->app->instance(ModuleRegistry::class, new ModuleRegistry);

    // The staff reports are the Financial role's: the same rule gates the pages and shows their cards.
    Gate::define('fake-reports.staff', fn (User $user): bool => $user->hasRole('Financial'));

    Route::middleware(['web', 'auth'])->prefix('fake-reports')->name('fake-reports.')->group(function (): void {
        Route::get('staff', fn (): string => 'staff report')->can('fake-reports.staff')->name('staff');
        Route::get('leave', fn (): string => 'leave report')->can('fake-reports.staff')->name('leave');
        Route::get('funding', fn (): string => 'funding report')->name('funding');
    });

    // The app has finished booting, so the router's name index is rebuilt the way its own booted hook does.
    $this->app['router']->getRoutes()->refreshNameLookups();
});

test('a module\'s cards are shown to a viewer their rule allows and hidden from one it does not', function () {
    registerReportCards(StaffReportCardsFake::class);
    $catalog = app(ReportCatalog::class);

    expect($catalog->for(User::factory()->role('Financial')->create()))->toBe([
        ['key' => 'staff-headcount', 'route' => 'fake-reports.staff', 'title' => 'Headcount report', 'lead' => 'Who works where.', 'icon' => 'nav-users', 'heading' => 'Staff module'],
        ['key' => 'staff-leave', 'route' => 'fake-reports.leave', 'title' => 'Leave report', 'lead' => 'Days taken and days left.', 'icon' => 'nav-calendar-check', 'heading' => 'Staff module'],
    ])->and($catalog->for(User::factory()->role('Team Member')->create()))->toBe([]);
});

test('cards keep the order modules registered in, and a module registered twice is read once', function () {
    registerReportCards(FundingReportCardsFake::class, StaffReportCardsFake::class, FundingReportCardsFake::class);
    $viewer = User::factory()->role('Financial')->create();
    config(['report-catalog-test.funding_viewers' => [$viewer->getKey()]]);

    expect(array_column(app(ReportCatalog::class)->for($viewer), 'key'))->toBe(['funding-pipeline', 'staff-headcount', 'staff-leave'])
        ->and(array_map(get_class(...), app(ModuleRegistry::class)->reportCardSources()))->toBe([FundingReportCardsFake::class, StaffReportCardsFake::class]);
});

test('a card that names a route which does not exist is a programming error, not a card quietly dropped', function () {
    registerReportCards(BrokenReportCardsFake::class);
    $viewer = User::factory()->role('Team Member')->create();

    expect(fn (): array => app(ReportCatalog::class)->for($viewer))->toThrow(LogicException::class, 'fake-reports.missing');
});

test('an administrator gets only the cards the rules give, and no sidebar item without one', function () {
    registerReportCards(FundingReportCardsFake::class);
    $without = User::factory()->role('Super Admin')->create();
    $with = User::factory()->role('Super Admin')->create();
    config(['report-catalog-test.funding_viewers' => [$with->getKey()]]);
    $destinations = app(Destinations::class);

    expect(app(ReportCatalog::class)->for($without))->toBe([])
        ->and($destinations->allows($without, 'system-reports.index'))->toBeFalse()
        ->and(overviewLinksOf($without))->not->toContain('system-reports.index')
        ->and(array_column(app(ReportCatalog::class)->for($with), 'key'))->toBe(['funding-pipeline'])
        ->and($destinations->allows($with, 'system-reports.index'))->toBeTrue()
        ->and(overviewLinksOf($with))->toContain('system-reports.index');
});

test('the reports page lists the viewer\'s cards as one flat grid while one module has cards for them', function () {
    registerReportCards(StaffReportCardsFake::class, FundingReportCardsFake::class);

    $this->actingAs(User::factory()->role('Financial')->create())
        ->get(route('system-reports.index'))
        ->assertOk()
        ->assertSee(__('reports_hub.title'))
        ->assertSee('data-testid="system-report-card-staff-headcount"', false)
        ->assertSee('data-testid="system-report-card-staff-leave"', false)
        ->assertSee('href="'.route('fake-reports.staff').'"', false)
        ->assertSee('href="'.route('fake-reports.leave').'"', false)
        ->assertSeeInOrder(['Headcount report', 'Who works where.', 'Leave report', 'Days taken and days left.'])
        ->assertDontSee('Staff module')
        ->assertDontSee('Funding pipeline')
        ->assertDontSee('data-testid="system-reports-empty"', false);
});

test('with cards from two modules the page groups them under each module\'s heading', function () {
    registerReportCards(StaffReportCardsFake::class, FundingReportCardsFake::class);
    $viewer = User::factory()->role('Financial')->create();
    config(['report-catalog-test.funding_viewers' => [$viewer->getKey()]]);

    $this->actingAs($viewer)
        ->get(route('system-reports.index'))
        ->assertOk()
        ->assertSeeInOrder(['Staff module', 'Headcount report', 'Leave report', 'Funding module', 'Funding pipeline'])
        ->assertSee('href="'.route('fake-reports.funding').'"', false);
});

test('a viewer with no cards gets the empty state, and a guest is sent to sign in', function () {
    registerReportCards(StaffReportCardsFake::class);

    $this->get('/reports')->assertRedirect(route('login'));

    $this->actingAs(User::factory()->role('Team Member')->create())
        ->get('/reports')
        ->assertOk()
        ->assertSee('data-testid="system-reports-empty"', false)
        ->assertSee(__('reports_hub.empty'))
        ->assertSee(__('reports_hub.empty_body'))
        ->assertDontSee('data-testid="system-report-card-', false);
});

test('the sidebar lists Reports in the overview only for a viewer with a card, named in both languages', function () {
    registerReportCards(StaffReportCardsFake::class);
    $allowed = User::factory()->role('Financial')->create();
    $refused = User::factory()->role('Team Member')->create();
    $destinations = app(Destinations::class);

    expect(overviewLinksOf($allowed))->toContain('system-reports.index')
        ->and(overviewLinksOf($refused))->not->toContain('system-reports.index')
        ->and($destinations->find('system-reports.index'))->toMatchArray(['label' => 'Reports', 'group' => 'overview', 'hero' => 'nav-file-chart-column']);

    $this->actingAs($allowed)->get(route('dashboard'))->assertOk()->assertSee('data-side-link="system-reports.index"', false);
    $this->actingAs($refused)->get(route('dashboard'))->assertOk()->assertDontSee('data-side-link="system-reports.index"', false);

    app()->setLocale('ar');

    expect($destinations->find('system-reports.index')['label'])->toBe('التقارير');
});

test('a card is a way in, never the gate: the page it opens still refuses who its own rule refuses', function () {
    registerReportCards(StaffReportCardsFake::class);
    $allowed = User::factory()->role('Financial')->create();
    $refused = User::factory()->role('Team Member')->create();
    $catalog = app(ReportCatalog::class);

    expect(array_column($catalog->for($allowed), 'route'))->toContain('fake-reports.staff')
        ->and($catalog->for($refused))->toBe([]);

    $this->actingAs($allowed)->get(route('fake-reports.staff'))->assertOk();
    $this->actingAs($refused)->get(route('fake-reports.staff'))->assertForbidden();
});
