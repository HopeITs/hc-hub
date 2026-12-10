<?php

namespace App\Providers;

use App\Actions\Fortify\ActiveAccountUserProvider;
use App\Actions\Fortify\AuthenticateUser;
use App\Actions\Fortify\RedirectIfTwoFactorRequired;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\ThrottledPasswordResetLinkRequest;
use App\Http\Controllers\ThrottledNewPasswordController;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse as SuccessfulPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\NewPasswordController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Modules\Core\Models\User;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);

        $this->registerPasswordResetBindings();
    }

    /**
     * Password reset answers every "email me a link" request the same way:
     * the same message, status and redirect whether the email is unknown,
     * belongs to an account that lost access, or was sent a link a moment
     * ago. Only a refused request (the limits in
     * ThrottledPasswordResetLinkRequest, and ThrottledNewPasswordController
     * for setting the new password) answers differently, and those count
     * every email alike. A refused reset always says the link is invalid,
     * never that the email is unknown.
     */
    private function registerPasswordResetBindings(): void
    {
        $this->app->bind(SendPasswordResetLinkRequest::class, ThrottledPasswordResetLinkRequest::class);
        $this->app->bind(NewPasswordController::class, ThrottledNewPasswordController::class);

        $this->app->bind(
            SuccessfulPasswordResetLinkRequestResponseContract::class,
            fn (): SuccessfulPasswordResetLinkRequestResponse => new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT),
        );
        $this->app->bind(
            FailedPasswordResetLinkRequestResponseContract::class,
            fn (): SuccessfulPasswordResetLinkRequestResponse => new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT),
        );
        $this->app->bind(
            FailedPasswordResetResponseContract::class,
            fn (): FailedPasswordResetResponse => new FailedPasswordResetResponse(Password::INVALID_TOKEN),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        // After the password: the authenticator app challenge, or an emailed code.
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorRequired::class);

        // Log in and confirm against users.email / users.password, with our own limits.
        Fortify::authenticateUsing(new AuthenticateUser);
        Fortify::confirmPasswordsUsing(
            fn (User $user, ?string $password): bool => AuthenticateUser::confirmsPassword($user, $password),
        );

        // The password typed at login also counts as a password confirmation.
        Event::listen(fn (Login $event) => AuthenticateUser::confirmPasswordCheckedAtLogin($event));

        // A passkey skips the password check, so check the account may still sign in.
        Passkeys::authorizeLoginUsing(fn (Request $request, PasskeyUser $user): bool => $user instanceof User && ! $user->hasLostAccess());

        // Password reset finds only accounts that may still sign in
        // (config/auth.php, providers.active_users), and sets the new
        // password with the same rules as user:create.
        Auth::provider('active-accounts', fn (Application $app, array $config): ActiveAccountUserProvider => new ActiveAccountUserProvider($app->make('hash'), $config['model']));
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn () => view('pages::auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('pages::auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('pages::auth.confirm-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('pages::auth.forgot-password'));
        Fortify::resetPasswordView(fn (Request $request) => view('pages::auth.reset-password', ['request' => $request]));
    }

    /**
     * Configure rate limiting.
     *
     * The `two-factor` limiter guards both second steps: Fortify's POST
     * /two-factor-challenge (authenticator or recovery code) and the app's
     * POST email-two-factor-challenge. Whoever reaches either already knows
     * the account's password, so a per-minute limit alone still allowed
     * about 7,200 guesses a day; the hourly and daily caps bring that down
     * to 30. Each limit needs its own `by` key: ThrottleRequests keys a
     * limit by limiter name plus `by` value, not by its decay, so limits
     * sharing a key would share one counter.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            $loginId = $request->session()->get('login.id');

            return [
                Limit::perMinute(5)->by('minute:'.$loginId),
                Limit::perHour(15)->by('hour:'.$loginId),
                Limit::perDay(30)->by('day:'.$loginId),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            // The first key is the caller's to choose (any credential id, or
            // a fresh session on every request), so it alone limits nothing
            // for a script. The second caps each IP whatever it sends.
            return [
                Limit::perMinute(10)->by(($credentialId ?: $request->session()->getId()).'|'.$request->ip()),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });
    }
}
