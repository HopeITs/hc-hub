<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Employees\CreateEmployeeAccount;
use Modules\Hr\Actions\Employees\TemporaryPassword;
use Modules\Hr\Models\Employee;

/**
 * A new account's own temporary password (hc-hr, decided 2026-12-02): HR
 * hands it over, the person changes it at the first sign-in, and it lapses
 * unused.
 */
function accountWithTemporaryPassword(): array
{
    $employee = Employee::query()->findOrFail(insertHrEmployee());
    $user = app(CreateEmployeeAccount::class)->createLogin($employee, 'sami.haddad@hcsyria.org');

    return [$user->fresh(), $user->fresh()->handableTemporaryPassword()];
}

test('a new login gets its own readable temporary password, kept encrypted', function () {
    [$user, $temporary] = accountWithTemporaryPassword();

    expect($temporary)->toMatch('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/')
        ->and($user->must_change_password)->toBeTrue()
        ->and(DB::table('users')->where('id', $user->id)->value('temporary_password'))->not->toContain($temporary)
        ->and($user->toArray())->not->toHaveKey('temporary_password');
});

test('signing in with it leads to the security page until a new password is chosen', function () {
    [$user, $temporary] = accountWithTemporaryPassword();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $temporary])->assertSessionHasNoErrors();
    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));

    Livewire::actingAs($user)->test('pages::settings.security')
        ->assertSee(__('settings.temporary_password_heading'))
        ->set('currentPassword', $temporary)
        ->set('newPassword', 'a-brand-new-secret-9')
        ->set('newPassword_confirmation', 'a-brand-new-secret-9')
        ->call('updatePassword')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->must_change_password)->toBeFalse()
        ->and($user->temporary_password)->toBeNull();

    $this->get(route('dashboard'))->assertOk();
});

test('a wrong current password changes nothing', function () {
    [$user] = accountWithTemporaryPassword();

    Livewire::actingAs($user)->test('pages::settings.security')
        ->set('currentPassword', 'not-it')
        ->set('newPassword', 'a-brand-new-secret-9')
        ->set('newPassword_confirmation', 'a-brand-new-secret-9')
        ->call('updatePassword')
        ->assertHasErrors(['currentPassword']);

    expect($user->fresh()->must_change_password)->toBeTrue();
});

test('an expired temporary password no longer signs in, and HR can issue a new one', function () {
    [$user, $temporary] = accountWithTemporaryPassword();

    $this->travel(15)->days();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $temporary])
        ->assertSessionHasErrors(['password' => __('auth.temporary_password_expired')]);
    $this->assertGuest();

    $fresh = app(TemporaryPassword::class)->issue($user->fresh());

    expect($fresh)->not->toBe($temporary)
        ->and(User::query()->find($user->id)->handableTemporaryPassword())->toBe($fresh);
});
