<?php

use App\Support\Desk\Destinations;
use App\Support\Modules\Contracts\SettingCardSource;
use App\Support\Modules\ModuleRegistry;
use App\Support\Settings\SettingCatalog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Support\Settings\ReferenceTables;
use Spatie\Permission\Models\Permission;

/*
| Hub navigation N11 (D21, shaped like the reports place, D5): one Settings
| place in Administration. Every module adds its organisation settings as
| cards through ModuleRegistry::addSettingCards(), each shown by its page's
| (or tab's) own rule; the page a card opens keeps its own check.
*/

final class FakeSettingCards implements SettingCardSource
{
    public function heading(): string
    {
        return 'Fake module';
    }

    public function cards(): array
    {
        return [
            ['key' => 'fake-colours', 'route' => 'fake-settings.page', 'parameters' => ['tab' => 'colours'], 'title' => 'Colours', 'lead' => 'The colours the hub uses.', 'icon' => 'nav-settings', 'allows' => fn (User $user): bool => $user->can('fake-settings.manage')],
        ];
    }
}

final class BrokenSettingCards implements SettingCardSource
{
    public function heading(): string
    {
        return 'Broken module';
    }

    public function cards(): array
    {
        return [
            ['key' => 'broken', 'route' => 'fake-settings.missing', 'parameters' => [], 'title' => 'Broken', 'lead' => 'Never built.', 'icon' => 'nav-settings', 'allows' => fn (User $user): bool => true],
        ];
    }
}

/**
 * The pages the sidebar's administration group links for a viewer.
 *
 * @return list<string>
 */
function administrationLinksOf(User $user): array
{
    return array_column(collect(app(Destinations::class)->sidebarFor($user))->firstWhere('group', 'administration')['items'] ?? [], 'route');
}

describe('the catalog and page', function () {
    beforeEach(function (): void {
        Gate::define('fake-settings.manage', fn (User $user): bool => $user->hasRole('Financial'));

        Route::middleware(['web', 'auth'])->get('fake-settings', fn (): string => 'fake settings')
            ->can('fake-settings.manage')->name('fake-settings.page');
        $this->app['router']->getRoutes()->refreshNameLookups();

        app(ModuleRegistry::class)->addSettingCards(FakeSettingCards::class);
        app(ModuleRegistry::class)->addSettingCards(FakeSettingCards::class);
    });

    test('a module\'s card is shown, once, to a viewer its rule allows and linked with its parameters', function () {
        $allowed = User::factory()->role('Financial')->create();

        expect(collect(app(SettingCatalog::class)->for($allowed))->where('heading', 'Fake module')->values()->all())->toBe([
            ['key' => 'fake-colours', 'route' => 'fake-settings.page', 'parameters' => ['tab' => 'colours'], 'title' => 'Colours', 'lead' => 'The colours the hub uses.', 'icon' => 'nav-settings', 'heading' => 'Fake module'],
        ]);

        $this->actingAs($allowed)->get('/settings/organisation')
            ->assertOk()
            ->assertSee(__('settings_hub.title'))
            ->assertSee('data-testid="organisation-setting-card-fake-colours"', false)
            ->assertSee('href="'.route('fake-settings.page', ['tab' => 'colours']).'"', false)
            ->assertDontSee('data-testid="organisation-settings-empty"', false);
    });

    test('a viewer without a card gets the empty state and no sidebar item; a guest signs in', function () {
        $refused = User::factory()->create();

        $this->get(route('organisation-settings.index'))->assertRedirect(route('login'));

        $this->actingAs($refused)->get(route('organisation-settings.index'))
            ->assertOk()
            ->assertSee('data-testid="organisation-settings-empty"', false)
            ->assertDontSee('data-testid="organisation-setting-card-', false);

        expect(administrationLinksOf($refused))->not->toContain('organisation-settings.index')
            ->and(app(Destinations::class)->allows($refused, 'organisation-settings.index'))->toBeFalse();
    });

    test('the sidebar lists Settings in Administration for a viewer with a card, named in both languages', function () {
        $allowed = User::factory()->role('Financial')->create();
        $destinations = app(Destinations::class);

        expect(administrationLinksOf($allowed))->toContain('organisation-settings.index')
            ->and($destinations->find('organisation-settings.index'))->toMatchArray(['label' => 'Settings', 'group' => 'administration']);

        app()->setLocale('ar');

        expect($destinations->find('organisation-settings.index')['label'])->toBe('الإعدادات');
    });

    test('a card that names a missing route is a programming error', function () {
        app(ModuleRegistry::class)->addSettingCards(BrokenSettingCards::class);

        expect(fn (): array => app(SettingCatalog::class)->for(User::factory()->create()))->toThrow(LogicException::class, 'fake-settings.missing');
    });
});

describe('the modules\' cards', function () {
    beforeEach(function (): void {
        $this->withPermissions = function (User $user, string ...$permissions): User {
            $user->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));

            return $user->fresh();
        };
    });

    /**
     * Every card the viewer gets opens with 200 for them (following the narrative questions' redirect).
     *
     * @param  list<array{key: string, route: string, parameters: array<string, string|int>}>  $cards
     */
    function assertEveryCardOpens(User $viewer, array $cards): void
    {
        foreach ($cards as $card) {
            test()->actingAs($viewer)->followingRedirects()
                ->get(route($card['route'], $card['parameters']))
                ->assertOk();
        }
    }

    test('an administrator sees Tracking\'s cards their pages open to, each opening for them', function () {
        $admin = userWithRole('Super Admin');
        $cards = collect(app(SettingCatalog::class)->for($admin));

        // The risk library opens only to the MEAL Manager slot (RiskLibraryPolicy), administrators included: no card.
        expect($cards->pluck('key')->filter(fn (string $key): bool => str_starts_with($key, 'tracking-'))->values()->all())
            ->toBe(['tracking-sectors', 'tracking-evidence-types', 'tracking-narrative-questions']);

        $this->actingAs($admin)->get(route('admin.risk-library.index'))->assertForbidden();

        assertEveryCardOpens($admin, $cards->where('heading', 'settings_hub.headings.tracking')->values()->all());

        $this->actingAs($admin)->get(route('organisation-settings.index'))
            ->assertOk()
            ->assertSee('data-testid="organisation-setting-card-tracking-sectors"', false)
            ->assertSee(__('settings_hub.headings.tracking'));
    });

    test('national HR sees one card per HR settings table, each opening its tab', function () {
        $hr = ($this->withPermissions)(User::factory()->role('HR-SYR')->create(), 'project-basics.view');
        $cards = app(SettingCatalog::class)->for($hr);

        expect(array_column($cards, 'key'))->toBe(array_map(fn (string $table): string => 'hr-'.$table, ReferenceTables::keys()))
            ->and(array_column($cards, 'key'))->toHaveCount(8)
            ->and($cards[0]['parameters'])->toBe(['tab' => 'contract-types']);

        assertEveryCardOpens($hr, $cards);

        $this->actingAs($hr)->get(route('organisation-settings.index'))
            ->assertOk()
            ->assertSee('href="'.route('hr.settings.index', ['tab' => 'departments']).'"', false);
    });

    test('a regional HR role gets the cards its tabs allow, and none without the HR settings right', function () {
        $city = City::factory()->create(['is_active' => true]);
        $role = 'HR-'.strtoupper(trim($city->slug));
        $regional = ($this->withPermissions)(User::factory()->role($role)->create(), 'project-basics.view');
        $withoutRight = User::factory()->role($role)->create();

        expect(array_column(app(SettingCatalog::class)->for($regional), 'key'))->toHaveCount(8)
            ->and(app(SettingCatalog::class)->for($withoutRight))->toBe([]);

        assertEveryCardOpens($regional, app(SettingCatalog::class)->for($regional));
    });

    test('an employee gets no card and no Settings item', function () {
        $employee = ($this->withPermissions)(userWithRole('employee'), 'leaves.view-own', 'news.view', 'checklists.view-own', 'archives.view');

        expect(app(SettingCatalog::class)->for($employee))->toBe([])
            ->and(administrationLinksOf($employee))->not->toContain('organisation-settings.index');

        $this->actingAs($employee)->get(route('organisation-settings.index'))
            ->assertOk()
            ->assertSee('data-testid="organisation-settings-empty"', false);
    });

    test('Tracking\'s four pages and HR settings fold under the one Settings item, still highlighted when open', function () {
        $admin = ($this->withPermissions)(userWithRole('Super Admin'), 'project-basics.view');
        $destinations = app(Destinations::class);
        $links = administrationLinksOf($admin);

        expect($links)->toContain('organisation-settings.index')
            ->and($links)->not->toContain('admin.sectors.index')
            ->and($links)->not->toContain('admin.risk-library.index')
            ->and($links)->not->toContain('admin.evidence-types.index')
            ->and($links)->not->toContain('admin.narrative-questions.index')
            ->and($links)->not->toContain('hr.settings.index');

        foreach (['admin.sectors.index', 'admin.evidence-types.index', 'admin.narrative-questions.index', 'hr.settings.index'] as $route) {
            expect($destinations->allows($admin, $route))->toBeTrue()
                ->and($destinations->currentFor($admin, $route)['route'] ?? null)->toBe('organisation-settings.index');
        }
    });
});
