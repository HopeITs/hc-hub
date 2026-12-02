<x-layouts::auth :title="__('authentication.confirm_password')">
    <div class="flex flex-col gap-6">
        <x-auth-header
            :title="__('authentication.confirm_password')"
            :description="__('authentication.this_is_a_secure_area_of_the_application_please_confirm_your')"
        />

        <x-auth-session-status class="text-center" :status="session('status')" />

        <x-passkey-verify
            options-route="passkey.confirm-options"
            submit-route="passkey.confirm"
            :label="__('authentication.confirm_with_passkey')"
            :loading-label="__('authentication.confirming')"
            :separator="__('authentication.or_confirm_with_password')"
        />

        <form method="POST" action="{{ route('password.confirm.store') }}" class="flex flex-col gap-6" x-data="{ busy: false }" x-on:submit="busy = true" x-on:pageshow.window="busy = false">
            @csrf

            <div>
                <x-ui.form-input
                    id="confirm-password"
                    :label="__('common.password')"
                    name="password"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="__('common.password')"
                    :aria-invalid="$errors->has('password') ? 'true' : null"
                />
                @error('password')
                    <p class="form-error">
                        <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                        {{ $message }}
                    </p>
                @enderror
            </div>

            <x-ui.button type="submit" tone="primary" size="lg" class="w-full" x-bind:disabled="busy" x-bind:aria-busy="busy" data-test="confirm-password-button">
                <span x-show="! busy">{{ __('common.confirm') }}</span>
                <span x-show="busy" x-cloak>{{ __('authentication.confirming') }}</span>
            </x-ui.button>
        </form>
    </div>
</x-layouts::auth>
