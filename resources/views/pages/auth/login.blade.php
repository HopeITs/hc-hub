<x-layouts::auth.login :title="__('authentication.sign_in')">
    {{-- hc-hr's sign-in page (livewire/auth/login), with the Hub's own wordmark. --}}
    <section class="flex min-h-[86.7dvh] items-center justify-center px-4 py-10">
        <div class="w-full">
            {{-- 10px higher than its place above the card; the card itself does not move. --}}
            <div class="mx-auto mb-8 w-[200px] -translate-y-[10px]" data-test="login-logo">
                <img src="{{ asset('logo-hub.png') }}" alt="{{ config('app.name') }}" width="828" height="222" class="h-auto w-full dark:hidden" data-no-dim />
                <img src="{{ asset('logo-hub-white.png') }}" alt="{{ config('app.name') }}" width="828" height="222" class="hidden h-auto w-full dark:block" data-no-dim />
            </div>

            {{-- Corners 10px rounder than the 12px card radius, on this card only. --}}
            <div class="w-full rounded-[22px] border border-line-soft bg-card p-6 shadow-e1 sm:p-9" data-test="login-card">
                <header class="mb-7 text-center">
                    <h1 class="login-title">{{ __('authentication.sign_in') }}</h1>
                    <p class="mt-2 text-small text-ink-2">{{ __('authentication.please_enter_your_credentials_to_sign_in') }}</p>
                </header>

                <x-auth-session-status class="mb-5 justify-center text-center" :status="session('status')" />

                <form
                    method="POST"
                    action="{{ route('login.store') }}"
                    class="login-form space-y-6"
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
                            autocomplete="email"
                            placeholder="email@example.com"
                            dir="ltr"
                            :aria-invalid="$errors->has('email') ? 'true' : null"
                        />
                        @error('email')
                            <p class="form-error" role="alert" data-test="login-email-error">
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
                            placeholder="••••••••"
                            viewable
                            :aria-invalid="$errors->has('password') ? 'true' : null"
                        />
                        @error('password')
                            <p class="form-error" role="alert" data-test="login-password-error">
                                <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                                {{ $message }}
                            </p>
                        @enderror
                    </div>

                    {{-- Wraps onto two lines on a narrow phone instead of running the two labels together. --}}
                    <div class="flex flex-wrap items-center justify-between gap-x-4">
                        <label for="login-remember" class="flex min-h-11 cursor-pointer items-center gap-2.5 text-small font-medium text-ink-2">
                            <input id="login-remember" type="checkbox" name="remember" value="1" class="login-check" @checked(old('remember')) />
                            {{ __('authentication.remember_me') }}
                        </label>

                        @if (Route::has('password.request'))
                            <a
                                href="{{ route('password.request') }}"
                                class="inline-flex min-h-11 items-center text-small font-semibold text-ink underline decoration-line-strong underline-offset-4 hover:decoration-ink"
                                data-test="login-forgot-password"
                            >
                                {{ __('authentication.forgot_password') }}
                            </a>
                        @endif
                    </div>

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

                    {{-- Corners 5px rounder than the 8px button radius, on this button only. --}}
                    <x-button type="submit" full class="login-submit" x-bind:disabled="busy" x-bind:aria-busy="busy" data-test="login-button">
                        <span x-show="! busy">{{ __('authentication.sign_in') }}</span>
                        <span x-show="busy" x-cloak>{{ __('authentication.signing_in') }}</span>
                    </x-button>
                </form>
            </div>
        </div>
    </section>
</x-layouts::auth.login>
