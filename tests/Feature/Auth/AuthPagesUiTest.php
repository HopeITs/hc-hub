<?php

use Modules\Core\Models\User;

test('the login page follows hc-hr: the Hub wordmark over a wide card, no language switch, its notice in a footer', function () {
    $html = $this->get(route('login'))->assertOk()->getContent();

    expect($html)
        ->toContain('form-box-input')
        ->toContain('logo-hub.png')
        ->toContain('login-title')
        ->toContain('class="login-check"')
        ->toContain('name="remember"')
        ->toContain('<footer')
        ->not->toContain('data-test="auth-locale-toggle"')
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

test('the password reset pages use the shared field, a busy submit and a way back to sign in', function () {
    $this->get(route('password.request'))
        ->assertOk()
        ->assertSee('form-box-input', false)
        ->assertSee('x-bind:disabled="busy"', false)
        ->assertSee('data-test="forgot-password-back"', false);

    $html = $this->get(route('password.reset', ['token' => 'some-token', 'email' => 'person@example.com']))->assertOk()->getContent();

    expect($html)
        ->toContain('form-box-input')
        ->toContain('name="token" value="some-token"')
        ->toContain('value="person@example.com"')
        ->toContain('autocomplete="new-password"')
        ->toContain('data-test="toggle-password"')
        ->toContain('data-test="reset-password-back"');
});

test('the password reset pages read right to left in arabic', function () {
    $this->withSession(['locale' => 'ar']);

    $this->get(route('password.request'))
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee(__('authentication.send_reset_link', [], 'ar'));
});

test('the language buttons of the other sign-in pages grow to the control height on touch and read in the dark muted ink', function () {
    $html = $this->get(route('password.request'))->assertOk()->getContent();

    expect($html)
        ->toContain('pointer-coarse:min-h-11')
        ->toContain('pointer-coarse:min-w-11')
        ->toContain('text-secondary-dark hover:text-secondary-dark')
        ->not->toContain('text-xs text-secondary-medium');
});
