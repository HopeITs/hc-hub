<?php

use App\Support\Home\HomeLayout;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;

/*
| Weather, date and time (hr-glance), hc-hr's glance card: Damascus time for
| the browser to keep turning, and the weather in the viewer's work city from
| Open-Meteo, else MET Norway (modules/Hr/Support/Desk/WeatherFeed.php),
| asked once per city and remembered. First and one size on a home screen.
*/

function glanceViewer(string $slug = 'DMS'): User
{
    $city = City::query()->create(['name_en' => 'Damascus', 'name_ar' => 'دمشق', 'slug' => $slug, 'code' => $slug, 'is_active' => true]);

    return User::factory()->create(['employee_id' => insertHrEmployee($city->id)]);
}

test('the glance card draws Damascus time and the weather in the viewer\'s city, asked once', function () {
    Http::preventStrayRequests();
    Http::fake(['api.open-meteo.com/*' => Http::response(['current' => ['temperature_2m' => 17.6, 'weather_code' => 61, 'is_day' => 1]])]);
    $this->travelTo('2026-11-11 07:05:00 UTC');
    $viewer = glanceViewer();

    Livewire::actingAs($viewer)->test('hr::desk.glance')
        ->assertSee('10:05')
        ->assertSeeHtml('data-testid="glance-scene"')
        ->assertSee('Rain')
        ->assertSee('18')
        ->assertSee('Damascus');
    Livewire::actingAs($viewer)->test('hr::desk.glance')->assertSee('Rain');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['latitude'] === 33.5138 && ! str_contains($request->url(), $viewer->email));
});

test('the glance card falls back to MET Norway, and says so quietly when neither answers', function () {
    Http::preventStrayRequests();
    Http::fake([
        'api.open-meteo.com/*' => Http::response('down', 503),
        'api.met.no/*' => Http::sequence()
            ->push(['properties' => ['timeseries' => [['data' => ['instant' => ['details' => ['air_temperature' => 4.2]], 'next_1_hours' => ['summary' => ['symbol_code' => 'heavysnow_night']]]]]]])
            ->push('down', 503),
    ]);

    Livewire::actingAs(glanceViewer('ALP'))->test('hr::desk.glance')->assertSee('Snow')->assertSee('4');

    Livewire::actingAs(glanceViewer('HMS'))->test('hr::desk.glance')->assertSee('Weather unavailable right now')->assertDontSeeHtml('data-testid="glance-scene"');
    // A failure is remembered for a while: no second wait on both sources.
    Livewire::actingAs(User::factory()->create(['employee_id' => insertHrEmployee(City::query()->where('slug', 'HMS')->value('id'))]))
        ->test('hr::desk.glance')->assertSee('Weather unavailable right now');

    Http::assertSentCount(4);
});

test('a viewer without a work city sees the weather in Damascus', function () {
    Http::preventStrayRequests();
    Http::fake(['api.open-meteo.com/*' => Http::response(['current' => ['temperature_2m' => 12.2, 'weather_code' => 0, 'is_day' => 1]])]);

    Livewire::actingAs(User::factory()->create())->test('hr::desk.glance')
        ->assertSee('Damascus')
        ->assertSee('Clear')
        ->assertDontSee('Weather unavailable right now');

    Http::assertSent(fn (Request $request): bool => $request['latitude'] === 33.5138);
});

test('the glance card is first on every home screen, at one fixed size', function () {
    $tiles = app(HomeLayout::class);
    $user = userWithRole('Team Member');
    $first = $tiles->clean($user, null)[0];

    expect($first)->toMatchArray(['key' => 'hr-glance', 'size' => '4x2', 'hidden' => false, 'fixed' => true])
        ->and($tiles->canResize('hr-glance'))->toBeFalse()
        ->and($tiles->size('hr-glance', '12x8'))->toBe('4x2')
        // A layout saved before the card existed gets it first too; after that it stays where it is put.
        ->and($tiles->clean($user, [['key' => 'tasks', 'size' => '6x4', 'pinned' => false, 'hidden' => false]])[0]['key'])->toBe('hr-glance')
        ->and(collect($tiles->clean($user, [['key' => 'tasks', 'size' => '6x4'], ['key' => 'hr-glance', 'size' => '4x2', 'hidden' => true]]))->firstWhere('key', 'hr-glance')['hidden'])->toBeTrue();
});

test('the glance card brings its own clock, so it ticks in a window of its own too', function () {
    expect(file_get_contents(base_path('modules/Hr/resources/views/pages/desk/⚡glance.blade.php')))->toContain("@vite('resources/js/home/clock.js')")
        ->and(file_get_contents(base_path('vite.config.js')))->toContain("'resources/js/home/clock.js'");

    $this->actingAs(User::factory()->create())->get(route('dashboard.window', 'hr-glance'))->assertOk()->assertSee('Weather, date and time');
});
