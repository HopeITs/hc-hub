<x-layouts::auth :title="__('authentication.reset_password_title')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('authentication.reset_password_title')" :description="__('authentication.reset_password_description')" />

        <form
            method="POST"
            action="{{ route('password.update') }}"
            class="flex flex-col gap-5"
            x-data="{ busy: false }"
            x-on:submit="busy = true"
            x-on:pageshow.window="busy = false"
        >
            @csrf

            <input type="hidden" name="token" value="{{ $request->route('token') }}">

            <div>
                <x-ui.form-input
                    id="reset-password-email"
                    :label="__('authentication.email_address')"
                    name="email"
                    type="email"
                    :value="old('email', $request->query('email'))"
                    required
                    autocomplete="email"
                    placeholder="email@example.com"
                    :aria-invalid="$errors->has('email') ? 'true' : null"
                />
                @error('email')
                    <p class="form-error" data-test="reset-password-email-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <div>
                <x-ui.form-input
                    id="reset-password-password"
                    :label="__('authentication.new_password')"
                    name="password"
                    type="password"
                    required
                    autofocus
                    autocomplete="new-password"
                    :placeholder="__('authentication.new_password')"
                    viewable
                    :aria-invalid="$errors->has('password') ? 'true' : null"
                />
                @error('password')
                    <p class="form-error" data-test="reset-password-password-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <div>
                <x-ui.form-input
                    id="reset-password-confirmation"
                    :label="__('authentication.confirm_new_password')"
                    name="password_confirmation"
                    type="password"
                    required
                    autocomplete="new-password"
                    :placeholder="__('authentication.confirm_new_password')"
                    viewable
                />
            </div>

            <x-ui.button type="submit" tone="primary" size="lg" class="w-full" x-bind:disabled="busy" x-bind:aria-busy="busy" data-test="reset-password-button">
                <span x-show="! busy">{{ __('authentication.save_new_password') }}</span>
                <span x-show="busy" x-cloak>{{ __('authentication.saving_new_password') }}</span>
            </x-ui.button>
        </form>

        <p class="text-center">
            <a
                href="{{ route('login') }}"
                class="inline-flex items-center gap-1 rounded-md type-meta font-semibold text-primary dark:text-brand-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary-medium"
                data-test="reset-password-back"
            >
                {{ __('authentication.back_to_sign_in') }}
            </a>
        </p>
    </div>
</x-layouts::auth>
