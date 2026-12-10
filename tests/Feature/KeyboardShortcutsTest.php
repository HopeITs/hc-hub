<?php

use App\Support\Desk\Destinations;
use App\Support\KeyboardShortcuts;
use Modules\Core\Models\User;

/**
 * hc-hr's keyboard shortcuts in the hub (UI unification phase 3, behind
 * UI_SWITCH_SHELL): "?" lists them, "g" then a letter opens a page the
 * person's sidebar shows.
 */
test('every go-to letter leads to the first of its pages the person may open', function () {
    $user = User::factory()->role('Super Admin')->create();
    $destinations = app(Destinations::class);
    $keys = app(KeyboardShortcuts::class)->goTo($user);

    expect($keys)->toHaveKey('d')
        ->and($keys['d']['href'])->toBe(route('dashboard'));

    foreach (KeyboardShortcuts::GoTo as $letter => $routes) {
        $first = collect($routes)->first(fn (string $route): bool => $destinations->allows($user, $route));

        expect($keys[$letter]['route'] ?? null)->toBe($first);
    }
});

test('a letter whose pages the person may not open is not offered', function () {
    $user = User::factory()->create();
    $destinations = app(Destinations::class);
    $keys = app(KeyboardShortcuts::class)->goTo($user);

    foreach (KeyboardShortcuts::GoTo as $letter => $routes) {
        $allowed = collect($routes)->contains(fn (string $route): bool => $destinations->allows($user, $route));

        expect(array_key_exists($letter, $keys))->toBe($allowed);
    }

    expect($keys)->not->toHaveKey('e');
});

test('the shortcut list is on every page only while the shell switch is on', function () {
    $this->actingAs(User::factory()->role('Super Admin')->create());

    config(['ui-switch.shell' => false]);
    $this->get(route('dashboard'))->assertOk()->assertDontSee('data-keyboard-shortcuts', false);

    config(['ui-switch.shell' => true]);
    $this->get(route('dashboard'))->assertOk()
        ->assertSee('data-keyboard-shortcuts', false)
        ->assertSee('data-go-to="d"', false)
        ->assertSee(__('navigation.shortcuts.title'));
});
