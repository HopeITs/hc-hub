<x-layouts::auth :title="__('common.two_factor_authentication')">
    <div class="flex flex-col gap-6">
        <div
            class="relative w-full h-auto"
            x-cloak
            x-data="{
                busy: false,
                showRecoveryInput: @js($errors->has('recovery_code')),
                code: '',
                recovery_code: '',
                focusOtp() {
                    this.$nextTick(() => this.$refs.otp?.querySelector('input')?.focus());
                },
                init() {
                    if (! this.showRecoveryInput) {
                        this.focusOtp();
                    }
                },
                toggleInput() {
                    this.showRecoveryInput = !this.showRecoveryInput;

                    this.code = '';
                    this.recovery_code = '';

                    $nextTick(() => {
                        this.showRecoveryInput
                            ? this.$refs.recovery_code?.focus()
                            : this.focusOtp();
                    });
                },
            }"
        >
            <div x-show="!showRecoveryInput" x-transition:enter="transition-opacity ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">
                <x-auth-header
                    :title="__('authentication.authentication_code')"
                    :description="__('authentication.enter_the_authentication_code_provided_by_your_authenticator')"
                />
            </div>

            <div x-show="showRecoveryInput" x-transition:enter="transition-opacity ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">
                <x-auth-header
                    :title="__('authentication.recovery_code')"
                    :description="__('authentication.please_confirm_access_to_your_account_by_entering_one_of_you')"
                />
            </div>

            <form method="POST" action="{{ route('two-factor.login.store') }}" x-on:submit="busy = true" x-on:pageshow.window="busy = false">
                @csrf

                <div class="space-y-5 text-center">
                    <div x-show="!showRecoveryInput" x-transition:enter="transition-opacity ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">
                        <div class="flex items-center justify-center my-5" x-ref="otp">
                            <flux:otp
                                x-model="code"
                                length="6"
                                name="code"
                                :label="__('authentication.authentication_code')"
                                label:sr-only
                                class="mx-auto"
                             />
                        </div>
                    </div>

                    <div x-show="showRecoveryInput" x-transition:enter="transition-opacity ease-out duration-150 motion-reduce:transition-none" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">
                        <div class="my-5">
                            <x-ui.form-input
                                id="recovery-code"
                                :label="__('authentication.recovery_code')"
                                :hide-label="true"
                                type="text"
                                name="recovery_code"
                                x-ref="recovery_code"
                                x-bind:required="showRecoveryInput"
                                autocomplete="one-time-code"
                                x-model="recovery_code"
                            />
                        </div>

                        @error('recovery_code')
                            <flux:text class="text-primary! dark:text-brand-text!">
                                {{ $message }}
                            </flux:text>
                        @enderror
                    </div>

                    <div class="flex justify-center">
                        <flux:checkbox name="remember_device" value="1" checked :label="__('authentication.trust_this_device')" data-test="trust-device" />
                    </div>

                    <x-ui.button type="submit" tone="primary" size="lg" class="w-full" x-bind:disabled="busy" x-bind:aria-busy="busy" >
                        <span x-show="! busy">{{ __('common.continue') }}</span>
                        <span x-show="busy" x-cloak>{{ __('authentication.signing_in') }}</span>
            </x-ui.button>
                </div>

                <div class="mt-5 space-x-0.5 text-sm leading-5 text-center">
                    <span class="opacity-50">{{ __('authentication.or_you_can') }}</span>
                    <div class="inline font-medium underline cursor-pointer opacity-80">
                        <span x-show="!showRecoveryInput" @click="toggleInput()">{{ __('authentication.login_using_a_recovery_code') }}</span>
                        <span x-show="showRecoveryInput" @click="toggleInput()">{{ __('authentication.login_using_an_authentication_code') }}</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
</x-layouts::auth>
