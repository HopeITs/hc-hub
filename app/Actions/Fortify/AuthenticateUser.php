<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Support\BackoffThrottle;
use App\Support\Turnstile;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;
use Modules\Core\Models\User;

/**
 * Logs people in with users.email and users.password, the hub's one account
 * table. An account whose linked employee is inactive cannot sign in
 * (User::hasLostAccess()); two-factor and passkeys follow as before.
 *
 * On top of Fortify's own limit (a few attempts a minute per email and IP),
 * failed logins are limited per IP across all emails (password spraying) and
 * per email across all IPs (distributed guessing). Only failures count, so a
 * whole office signing in from one IP is never blocked by its own logins.
 * A browser that signed in to the email before is held to a limit of its own
 * instead of the per-email one (see RecognisedBrowsers), so that limit cannot
 * be used to lock a colleague out.
 */
class AuthenticateUser
{
    /**
     * The session key holding which user's password a login just checked,
     * and when, until the login completes.
     */
    private const PasswordCheckedSessionKey = 'auth.password_checked';

    /**
     * Failed logins one IP may make, across all emails, per decay window.
     */
    public const MaxFailedLoginsPerIp = 30;

    /**
     * Failed logins one email may take, across all IPs, per decay window.
     */
    public const MaxFailedLoginsPerEmail = 10;

    /**
     * How long, in seconds, a failed login counts towards the limits.
     */
    public const FailedLoginDecaySeconds = 900;

    /**
     * Failed password confirmations one user may make from one IP per decay
     * window.
     */
    public const MaxFailedConfirmationsPerUserAndIp = 5;

    /**
     * How long, in seconds, a failed confirmation counts towards the limit
     * per user and IP.
     */
    public const FailedConfirmationsPerUserAndIpDecaySeconds = 60;

    /**
     * Failed password confirmations one user may make, across all IPs, per
     * decay window.
     */
    public const MaxFailedConfirmationsPerUser = 10;

    /**
     * How long, in seconds, a failed confirmation counts towards the limit
     * per user.
     */
    public const FailedConfirmationsPerUserDecaySeconds = 900;

    /**
     * Exponential backoff for the per-email and per-user limits: the first
     * time one trips it locks for this many seconds, then double that, and so
     * on. The first lockout equals the decay window, so a single burst of
     * failures behaves as before; repeat bursts are what get longer.
     */
    public const BackoffBaseSeconds = 900;

    /**
     * The longest a lockout can grow to. Kept to hours, not days, because
     * anyone can fail on purpose against someone else's email to lock it.
     */
    public const BackoffCapSeconds = 21600;

    /**
     * Resolve the user for valid credentials.
     *
     * An unknown email fails onto the email field (Fortify's default
     * behaviour); a known email with the wrong password fails onto the
     * password field instead, so the login form can point at the field that
     * actually needs fixing.
     *
     * @throws ValidationException
     */
    public function __invoke(Request $request): ?User
    {
        $email = (string) $request->input(Fortify::username());
        $password = (string) $request->input('password');

        if ($email === '' || $password === '') {
            return null;
        }

        // A browser that signed in to this email before counts its failures
        // on its own key, so a lockout strangers caused on the email (the
        // limit across all IPs) does not keep the account's owner out.
        $backoffKey = RecognisedBrowsers::failedLoginsKey($request, $email) ?? self::failedLoginsByEmailKey($email);

        $limits = [
            self::failedLoginsByIpKey($request) => [self::MaxFailedLoginsPerIp, self::FailedLoginDecaySeconds],
            $backoffKey => [self::MaxFailedLoginsPerEmail, self::FailedLoginDecaySeconds],
        ];

        self::ensureIsNotThrottled($request, $limits, Fortify::username(), 'auth.throttle', $backoffKey);

        // A failed human check counts against the IP only, never the email,
        // so a script cannot lock someone else's address out with it.
        if (! Turnstile::passes($request)) {
            RateLimiter::hit(self::failedLoginsByIpKey($request), self::FailedLoginDecaySeconds);

            throw ValidationException::withMessages([
                Turnstile::ResponseField => [trans('authentication.human_check_failed')],
            ]);
        }

        $user = self::findUserByEmail($email);

        if ($user === null || $user->hasLostAccess()) {
            self::recordFailures($limits, $backoffKey, self::MaxFailedLoginsPerEmail);

            return null;
        }

        if (! Hash::check($password, $user->password)) {
            self::recordFailures($limits, $backoffKey, self::MaxFailedLoginsPerEmail);

            app(LoginRateLimiter::class)->increment($request);

            // Throwing here skips Fortify's own Failed event, so fire it
            // without the password.
            event(new Failed('web', null, [Fortify::username() => $email]));

            throw ValidationException::withMessages([
                'password' => [trans('auth.failed')],
            ]);
        }

        // A temporary password HR handed over lapses unused (TemporaryPassword):
        // HR issues a new one from the employee's page.
        if ($user->must_change_password && ! $user->temporary_password_expires_at?->isFuture()) {
            throw ValidationException::withMessages([
                'password' => [trans('auth.temporary_password_expired')],
            ]);
        }

        RateLimiter::clear($backoffKey);
        BackoffThrottle::clear($backoffKey);

        $request->session()->put(self::PasswordCheckedSessionKey, [
            'user_id' => $user->id,
            'checked_at' => Date::now()->unix(),
        ]);

        return $user;
    }

    /**
     * Count the password typed at login as a password confirmation, so the
     * person is not asked for it again straight away (e.g. to turn on
     * two-factor authentication). Listens for the guard's Login event.
     *
     * Only the login that checked the password counts: the check is recorded
     * for that user and taken from the session at the next login, so a
     * two-factor challenge completed later still counts from the moment the
     * password was typed, while a passkey or remember-me login (or another
     * user's) after an unfinished password login confirms nothing.
     */
    public static function confirmPasswordCheckedAtLogin(Login $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $session = app('session.store');
        $passwordCheck = $session->pull(self::PasswordCheckedSessionKey);

        if (is_array($passwordCheck) && (string) ($passwordCheck['user_id'] ?? '') === (string) $event->user->getAuthIdentifier()) {
            $session->put('auth.password_confirmed_at', (int) $passwordCheck['checked_at']);
        }
    }

    /**
     * Whether the password is this user's password.
     *
     * Every failed check counts towards a limit per user and IP and one per
     * user across all IPs, so this cannot be used to guess the password:
     * once too many checks failed, the next one is refused (even with the
     * right password) until the limit lapses. A failed check is reported as a
     * Failed auth event (without the password), so the auth log sees it.
     *
     * @throws ValidationException
     */
    public static function confirmsPassword(User $user, #[\SensitiveParameter] ?string $password): bool
    {
        $request = request();
        $limits = [
            'confirm-password:'.$user->id.'|'.$request->ip() => [self::MaxFailedConfirmationsPerUserAndIp, self::FailedConfirmationsPerUserAndIpDecaySeconds],
            'confirm-password-user:'.$user->id => [self::MaxFailedConfirmationsPerUser, self::FailedConfirmationsPerUserDecaySeconds],
        ];

        $backoffKey = 'confirm-password-user:'.$user->id;

        self::ensureIsNotThrottled($request, $limits, 'password', 'auth.confirm_throttle', $backoffKey);

        if (self::accountFor($user->email, (string) $password) === null) {
            self::recordFailures($limits, $backoffKey, self::MaxFailedConfirmationsPerUser);

            event(new Failed('web', $user, [Fortify::username() => $user->email]));

            return false;
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::clear($key);
        }

        BackoffThrottle::clear($backoffKey);

        return true;
    }

    /**
     * Refuse the attempt when any of these limits has been reached.
     *
     * @param  array<string, array{int, int}>  $limits  max attempts and decay seconds, by rate limiter key
     * @param  string|null  $backoffKey  a key whose exponential backoff lockout also refuses the attempt
     *
     * @throws ValidationException
     */
    private static function ensureIsNotThrottled(Request $request, array $limits, string $field, string $messageKey, ?string $backoffKey = null): void
    {
        $seconds = $backoffKey === null ? 0 : BackoffThrottle::lockedForSeconds($backoffKey);
        $isThrottled = $seconds > 0;

        foreach ($limits as $key => [$maxAttempts]) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $isThrottled = true;
                $seconds = max($seconds, RateLimiter::availableIn($key));
            }
        }

        if (! $isThrottled) {
            return;
        }

        event(new Lockout($request));

        throw ValidationException::withMessages([
            $field => [trans($messageKey, [
                'seconds' => $seconds,
                'minutes' => (int) ceil($seconds / 60),
            ])],
        ]);
    }

    /**
     * Count one failed attempt against each of these limits.
     *
     * When the limit under $backoffKey is reached by it, that key is locked
     * out for longer than the last time (exponential backoff).
     *
     * @param  array<string, array{int, int}>  $limits  max attempts and decay seconds, by rate limiter key
     */
    private static function recordFailures(array $limits, string $backoffKey, int $backoffMaxAttempts): void
    {
        foreach ($limits as $key => [, $decaySeconds]) {
            RateLimiter::hit($key, $decaySeconds);
        }

        if (RateLimiter::tooManyAttempts($backoffKey, $backoffMaxAttempts)) {
            BackoffThrottle::escalate($backoffKey, self::BackoffBaseSeconds, self::BackoffCapSeconds);
        }
    }

    private static function failedLoginsByIpKey(Request $request): string
    {
        return 'login-failures-ip:'.$request->ip();
    }

    /**
     * The per-email key holds a hash of the email, so any email fits in the
     * cache key and no address is stored in the cache.
     */
    private static function failedLoginsByEmailKey(string $email): string
    {
        return 'login-failures-email:'.RecognisedBrowsers::emailFingerprint($email);
    }

    /**
     * The active account with this email, when the password matches it.
     */
    private static function accountFor(string $email, #[\SensitiveParameter] string $password): ?User
    {
        if ($email === '' || $password === '') {
            return null;
        }

        $user = self::findUserByEmail($email);

        return $user !== null && ! $user->hasLostAccess() && Hash::check($password, $user->password) ? $user : null;
    }

    private static function findUserByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }
}
