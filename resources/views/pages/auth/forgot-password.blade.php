<x-layouts::auth :title="__('authentication.forgot_password')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('authentication.forgot_password')" :description="__('authentication.forgot_password_description')" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" data-test="forgot-password-status" />

        <form
            method="POST"
            action="{{ route('password.email') }}"
            class="flex flex-col gap-5"
            x-data="{ busy: false }"
            x-on:submit="busy = true"
            x-on:pageshow.window="busy = false"
        >
            @csrf

            <div>
                <x-ui.form-input
                    id="forgot-password-email"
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
                    <p class="form-error" data-test="forgot-password-email-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <x-ui.button type="submit" tone="primary" size="lg" class="w-full" x-bind:disabled="busy" x-bind:aria-busy="busy" data-test="forgot-password-button">
                <span x-show="! busy">{{ __('authentication.send_reset_link') }}</span>
                <span x-show="busy" x-cloak>{{ __('authentication.sending_reset_link') }}</span>
            </x-ui.button>
        </form>

        <p class="text-center">
            <a
                href="{{ route('login') }}"
                class="inline-flex items-center gap-1 rounded-md type-meta font-semibold text-primary dark:text-brand-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium"
                data-test="forgot-password-back"
            >
                {{ __('authentication.back_to_sign_in') }}
            </a>
        </p>
    </div>
</x-layouts::auth>
