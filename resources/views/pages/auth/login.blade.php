<x-layouts::auth :title="__('authentication.sign_in')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('authentication.sign_in')" :description="__('authentication.please_enter_your_credentials_to_sign_in')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form
            method="POST"
            action="{{ route('login.store') }}"
            class="flex flex-col gap-5"
            x-data="{ busy: false }"
            x-on:submit="busy = true"
            x-on:pageshow.window="busy = false"
        >
            @csrf

            <div>
                <x-ui.form-input
                    id="login-email"
                    :label="__('authentication.email_address')"
                    name="email"
                    type="email"
                    :value="old('email')"
                    required
                    autofocus
                    autocomplete="email"
                    placeholder="email@example.com"
                    :aria-invalid="$errors->has('email') ? 'true' : null"
                />
                @error('email')
                    <p class="form-error" data-test="login-email-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <div>
                <x-ui.form-input
                    id="login-password"
                    :label="__('common.password')"
                    name="password"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="__('common.password')"
                    viewable
                    :aria-invalid="$errors->has('password') ? 'true' : null"
                />
                @error('password')
                    <p class="form-error" data-test="login-password-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <!-- Remember Me -->
            <flux:checkbox
                name="remember"
                :label="__('authentication.remember_me')"
                :checked="old('remember')"
                style="--color-accent: var(--color-primary); --color-accent-foreground: var(--color-white);"
            />

            @if (\App\Support\Turnstile::isEnabled())
                <!-- Human check (Cloudflare Turnstile) -->
                <div>
                    <div
                        class="cf-turnstile"
                        data-sitekey="{{ config('services.turnstile.site_key') }}"
                        data-language="{{ app()->getLocale() }}"
                        data-size="flexible"
                        data-theme="auto"
                        data-test="login-human-check"
                    ></div>
                    @error(\App\Support\Turnstile::ResponseField)
                        <p class="form-error">
                            <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                            {{ $message }}
                        </p>
                    @enderror
                </div>

                <script src="{{ \App\Support\Turnstile::Origin }}/turnstile/v0/api.js" async defer></script>
            @endif

            <x-ui.button type="submit" tone="primary" size="lg" class="w-full" x-bind:disabled="busy" x-bind:aria-busy="busy" data-test="login-button">
                <span x-show="! busy">{{ __('authentication.sign_in') }}</span>
                <span x-show="busy" x-cloak>{{ __('authentication.signing_in') }}</span>
            </x-ui.button>
        </form>

        @if (Route::has('password.request'))
            <p class="text-center">
                <a
                    href="{{ route('password.request') }}"
                    class="inline-flex items-center gap-1 rounded-md type-meta font-semibold text-primary dark:text-brand-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium"
                    data-test="login-forgot-password"
                >
                    {{ __('authentication.forgot_password') }}
                </a>
            </p>
        @endif
    </div>
</x-layouts::auth>
