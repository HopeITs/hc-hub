<?php

use App\Support\Desk\Destinations;
use App\Support\Modules\Contracts\SettingCardSource;
use App\Support\Modules\ModuleRegistry;
use App\Support\Settings\SettingCatalog;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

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

        expect(app(SettingCatalog::class)->for($allowed))->toBe([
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
        $refused = User::factory()->role('Team Member')->create();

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
