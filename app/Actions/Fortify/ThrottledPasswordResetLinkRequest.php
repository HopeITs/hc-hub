<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Fortify's "email me a reset link" request with limits per IP and per email
 * (FortifyServiceProvider binds it in place of Fortify's own). Fortify puts
 * no limit on POST /forgot-password, and the password broker only spaces out
 * links to one existing account, so without these anyone could flood a
 * colleague's inbox or send one request per address to the whole staff list.
 *
 * Every request counts, whether or not the email has an account, so a
 * refusal says nothing about which addresses exist.
 */
class ThrottledPasswordResetLinkRequest extends SendPasswordResetLinkRequest
{
    /**
     * Reset link requests one IP may make, across all emails, per decay window.
     */
    public const MaxRequestsPerIp = 20;

    /**
     * Reset link requests one email may take, across all IPs, per decay window.
     */
    public const MaxRequestsPerEmail = 5;

    /**
     * How long, in seconds, a request counts towards the limits.
     */
    public const DecaySeconds = 3600;

    /**
     * Refuse the request once either limit is reached; otherwise count it.
     *
     * @throws ValidationException
     */
    protected function passedValidation(): void
    {
        $email = (string) $this->input(Fortify::email());

        $limits = [
            'reset-link-ip:'.$this->ip() => self::MaxRequestsPerIp,
            'reset-link-email:'.RecognisedBrowsers::emailFingerprint($email) => self::MaxRequestsPerEmail,
        ];

        $seconds = 0;

        foreach ($limits as $key => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $seconds = max($seconds, RateLimiter::availableIn($key));
            }
        }

        if ($seconds > 0) {
            event(new Lockout($this));

            throw ValidationException::withMessages([
                Fortify::email() => [trans('authentication.reset_link_throttle', [
                    'minutes' => (int) ceil($seconds / 60),
                ])],
            ]);
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, self::DecaySeconds);
        }
    }
}
