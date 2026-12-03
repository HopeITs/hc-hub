<?php

use Modules\Core\Models\User;

test('the login page uses the shared field, a language switch, a busy submit and the forgot-password hint', function () {
    $html = $this->get(route('login'))->assertOk()->getContent();

    expect($html)
        ->toContain('form-box-input')
        ->toContain('data-test="auth-locale-toggle"')
        ->toContain('data-test="login-forgot-password"')
        ->toContain('data-test="toggle-password"')
        ->toContain('x-bind:disabled="busy"')
        ->not->toContain('border-blue-100')
        ->not->toContain('bg-blue-50');
});

test('a failed login shows the error under the field with an icon', function () {
    $this->from(route('login'))->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong-password']);

    $this->get(route('login'))->assertOk()->assertSee('form-error', false);
});

test('the password confirmation page uses the shared field and a busy submit', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('password.confirm'))
        ->assertOk()
        ->assertSee('form-box-input', false)
        ->assertSee('x-bind:disabled="busy"', false);
});

test('the login language buttons grow to the control height on touch and read in the dark muted ink', function () {
    $html = $this->get(route('login'))->assertOk()->getContent();

    expect($html)
        ->toContain('pointer-coarse:min-h-11')
        ->toContain('pointer-coarse:min-w-11')
        ->toContain('text-secondary-dark hover:text-secondary-dark')
        ->not->toContain('text-xs text-secondary-medium');
});
