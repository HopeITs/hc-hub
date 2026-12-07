<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Fortify\RecognisedBrowsers;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController;

/**
 * Fortify's "set a new password" controller with limits per IP and per email
 * (FortifyServiceProvider binds it in place of Fortify's own). Fortify puts no
 * limit on POST /reset-password, so without these anyone could guess reset
 * tokens for an email without end.
 *
 * Every request counts, whether or not the token is right or the email has an
 * account, so a refusal says nothing about which addresses exist.
 */
class ThrottledNewPasswordController extends NewPasswordController
{
    /**
     * New password submissions one IP may make, across all emails, per decay window.
     */
    public const MaxAttemptsPerIp = 30;

    /**
     * New password submissions one email may take, across all IPs, per decay window.
     */
    public const MaxAttemptsPerEmail = 10;

    /**
     * How long, in seconds, a submission counts towards the limits.
     */
    public const DecaySeconds = 3600;

    /**
     * Refuse the submission once either limit is reached; otherwise count it
     * and let Fortify reset the password.
     *
     * @throws ValidationException
     */
    public function store(Request $request): Responsable
    {
        $this->throttle($request);

        return parent::store($request);
    }

    /**
     * @throws ValidationException
     */
    private function throttle(Request $request): void
    {
        $email = (string) $request->input(Fortify::email());

        $limits = [
            'reset-password-ip:'.$request->ip() => self::MaxAttemptsPerIp,
            'reset-password-email:'.RecognisedBrowsers::emailFingerprint($email) => self::MaxAttemptsPerEmail,
        ];

        $seconds = 0;

        foreach ($limits as $key => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                $seconds = max($seconds, RateLimiter::availableIn($key));
            }
        }

        if ($seconds > 0) {
            event(new Lockout($request));

            throw ValidationException::withMessages([
                Fortify::email() => [trans('authentication.reset_password_throttle', [
                    'minutes' => (int) ceil($seconds / 60),
                ])],
            ]);
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, self::DecaySeconds);
        }
    }
}
