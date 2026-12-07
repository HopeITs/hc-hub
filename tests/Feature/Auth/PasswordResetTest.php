<?php

use App\Actions\Fortify\ThrottledPasswordResetLinkRequest;
use App\Http\Controllers\ThrottledNewPasswordController;
use App\Notifications\QueuedResetPassword;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Modules\Core\Models\User;

/**
 * Ask for a reset link on the forgot-password page, from the given IP.
 */
function requestResetLink(string $email, string $ip = '10.0.0.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from(route('password.request'))
        ->post(route('password.email'), ['email' => $email]);
}

/**
 * Submit the reset page with a token and a new password.
 */
function submitNewPassword(string $token, string $email, string $password, ?string $confirmation = null): TestResponse
{
    return test()->from(route('password.reset', ['token' => $token]))
        ->post(route('password.update'), [
            'token' => $token,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation ?? $password,
        ]);
}

test('a reset link asked for from the login page sets a new password the person can sign in with', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'person@example.com']);

    $this->get(route('login'))->assertSee(route('password.request'), false);

    requestResetLink('Person@Example.com')
        ->assertRedirect(route('password.request'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', __('passwords.sent'));

    $token = null;
    $resetUrl = null;
    Notification::assertSentTo($user, QueuedResetPassword::class, function (QueuedResetPassword $notification) use ($user, &$token, &$resetUrl): bool {
        $token = $notification->token;
        $resetUrl = $notification->toMail($user)->actionUrl;

        return true;
    });

    $this->get($resetUrl)->assertOk()->assertSee('value="person@example.com"', false);

    submitNewPassword($token, 'person@example.com', 'a-new-secret-9')
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', __('passwords.reset'));

    $this->assertGuest();

    $this->post(route('login.store'), ['email' => 'person@example.com', 'password' => 'a-new-secret-9'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
});

test('an unknown email, or one just sent a link, gets the same answer as a known one and no email', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'known@example.com']);

    $known = requestResetLink('known@example.com')->assertSessionHas('status', __('passwords.sent'))->assertSessionHasNoErrors();
    $unknown = requestResetLink('nobody@example.com')->assertSessionHas('status', __('passwords.sent'))->assertSessionHasNoErrors();
    $again = requestResetLink('known@example.com')->assertSessionHas('status', __('passwords.sent'))->assertSessionHasNoErrors();

    foreach ([$unknown, $again] as $response) {
        expect($response->getStatusCode())->toBe($known->getStatusCode())
            ->and($response->headers->get('Location'))->toBe($known->headers->get('Location'));
    }

    Notification::assertSentToTimes($user, QueuedResetPassword::class, 1);
    Notification::assertSentTimes(QueuedResetPassword::class, 1);
});

test('an expired reset link cannot set a password', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    $this->travel(61)->minutes();

    submitNewPassword($token, $user->email, 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('passwords.token')]);

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

test('a reset link works only once', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    submitNewPassword($token, $user->email, 'first-secret-9')->assertSessionHasNoErrors();

    submitNewPassword($token, $user->email, 'second-secret-9')
        ->assertSessionHasErrors(['email' => __('passwords.token')]);

    expect(Hash::check('first-secret-9', $user->fresh()->password))->toBeTrue();
});

test('a new password that breaks the password rules is refused and the link still works', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    submitNewPassword($token, $user->email, 'short')->assertSessionHasErrors('password');
    submitNewPassword($token, $user->email, 'a-new-secret-9', 'something-else-9')->assertSessionHasErrors('password');

    submitNewPassword($token, $user->email, 'a-new-secret-9')->assertSessionHasNoErrors();

    expect(Hash::check('a-new-secret-9', $user->fresh()->password))->toBeTrue();
});

test('an account that lost access gets the same answer and no email, and cannot use a reset link', function () {
    Notification::fake();
    $user = User::query()->findOrFail(insertHrUser(insertHrEmployee(isActive: false), 'former@example.com'));

    requestResetLink('former@example.com')
        ->assertRedirect(route('password.request'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', __('passwords.sent'));

    Notification::assertNothingSent();

    // A link sent before the employee left (or imported from HR) no longer works.
    $token = Password::broker()->createToken($user);

    submitNewPassword($token, 'former@example.com', 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('passwords.token')]);

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

test('reset link requests are limited per email across ips', function () {
    Notification::fake();
    Event::fake([Lockout::class]);

    foreach (range(1, ThrottledPasswordResetLinkRequest::MaxRequestsPerEmail) as $attempt) {
        requestResetLink('target@example.com', "10.0.0.{$attempt}")->assertSessionHasNoErrors();
    }

    requestResetLink('Target@Example.com', '10.0.1.1')
        ->assertSessionHasErrors(['email' => __('authentication.reset_link_throttle', ['minutes' => 60])]);

    Event::assertDispatched(Lockout::class);

    requestResetLink('someone-else@example.com', '10.0.1.1')->assertSessionHasNoErrors();
});

test('reset link requests are limited per ip across emails', function () {
    Notification::fake();

    foreach (range(1, ThrottledPasswordResetLinkRequest::MaxRequestsPerIp) as $attempt) {
        requestResetLink("person{$attempt}@example.com", '10.0.0.9')->assertSessionHasNoErrors();
    }

    requestResetLink('one-more@example.com', '10.0.0.9')
        ->assertSessionHasErrors(['email' => __('authentication.reset_link_throttle', ['minutes' => 60])]);

    requestResetLink('one-more@example.com', '10.0.0.10')->assertSessionHasNoErrors();
});

test('the reset email reads in the person\'s language', function () {
    config(['mail.default' => 'array']);
    $user = User::factory()->create(['locale' => 'ar']);

    requestResetLink($user->email)->assertSessionHasNoErrors();

    $email = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    expect($email->getSubject())->toBe('إعادة تعيين كلمة المرور')
        ->and(html_entity_decode((string) $email->getHtmlBody()))
        ->toContain('dir="rtl"')
        ->toContain('تنتهي صلاحية هذا الرابط بعد 60 دقيقة.');
});

test('the reset email is queued, not sent while the request waits', function () {
    Notification::fake();
    $user = User::factory()->create();

    requestResetLink($user->email)->assertSessionHasNoErrors();

    Notification::assertSentTo($user, QueuedResetPassword::class, fn (QueuedResetPassword $notification): bool => $notification instanceof ShouldQueue);
});

test('new password submissions are limited per email across ips', function () {
    Event::fake([Lockout::class]);

    foreach (range(1, ThrottledNewPasswordController::MaxAttemptsPerEmail) as $attempt) {
        test()->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"]);
        submitNewPassword('wrong-token', 'target@example.com', 'a-new-secret-9')
            ->assertSessionHasErrors(['email' => __('passwords.token')]);
    }

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.1.1']);
    submitNewPassword('wrong-token', 'Target@Example.com', 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('authentication.reset_password_throttle', ['minutes' => 60])]);

    Event::assertDispatched(Lockout::class);

    submitNewPassword('wrong-token', 'someone-else@example.com', 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('passwords.token')]);
});

test('new password submissions are limited per ip across emails', function () {
    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);

    foreach (range(1, ThrottledNewPasswordController::MaxAttemptsPerIp) as $attempt) {
        submitNewPassword('wrong-token', "person{$attempt}@example.com", 'a-new-secret-9')
            ->assertSessionHasErrors(['email' => __('passwords.token')]);
    }

    submitNewPassword('wrong-token', 'one-more@example.com', 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('authentication.reset_password_throttle', ['minutes' => 60])]);

    test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.10']);
    submitNewPassword('wrong-token', 'one-more@example.com', 'a-new-secret-9')
        ->assertSessionHasErrors(['email' => __('passwords.token')]);
});
