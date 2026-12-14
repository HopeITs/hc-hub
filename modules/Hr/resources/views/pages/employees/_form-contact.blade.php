{{-- The employee form's Contact section, laid out as HR's contact tab: employment, then contact details. --}}
@use('Modules\Hr\Actions\Employees\CreateEmployeeAccount')
<div @class(['hidden' => $activeTab !== 'contact']) data-tab-panel="contact">
    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.employment_info') }}</x-hr::field.heading>
        <div class="flex flex-col">
            <x-hr::field.input wire:model.live.debounce.500ms="form.username" :label="__('hr_employees.fields.username')" :hint="__('hr_employees.form.username_help')" maxlength="255" required dir="ltr" :suffix="$createAccount ? CreateEmployeeAccount::DOMAIN : null" />
            @if ($mayHaveAccount)
                <x-hr::field.check wire:model.live="createAccount" :label="__('hr_employees.form.create_account')" data-test="create-account" />
                <p class="hr-hint !mt-0" dir="auto">{{ __('hr_employees.form.create_account_help', ['email' => $workEmail]) }}</p>
                <x-hr::field.error name="createAccount" />
                @if ($hrInScope && ($temporary = $this->temporaryPasswordState()) !== null)
                    <div class="hr-hint mt-2 grid gap-1" data-test="temporary-password">
                        @if ($temporary['password'] !== null)
                            <span>{{ __('hr_employees.form.temporary_password', ['until' => $temporary['expires']]) }}</span>
                            <code class="w-fit rounded bg-secondary-soft px-2 py-1 text-base tabular-nums dark:bg-line" dir="ltr">{{ $temporary['password'] }}</code>
                        @else
                            <span>{{ __('hr_employees.form.temporary_password_expired') }}</span>
                        @endif
                        <button type="button" class="w-fit underline" wire:click="reissueTemporaryPassword" data-test="reissue-temporary-password">{{ __('hr_employees.form.temporary_password_reissue') }}</button>
                    </div>
                @endif
            @else
                <p class="hr-hint" data-test="account-at-contract">{{ __('hr_employees.form.account_at_contract') }}</p>
            @endif
        </div>
        <x-hr::field.input wire:model="form.work_phone" :label="__('hr_employees.fields.work_phone')" :hint="__('hr_employees.form.phone_help')" type="tel" maxlength="10" dir="ltr" />
    </div>

    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.contact_info') }}</x-hr::field.heading>
        <x-hr::field.input wire:model="form.personal_phone" :label="__('hr_employees.fields.personal_phone')" :hint="__('hr_employees.form.phone_help')" type="tel" maxlength="10" dir="ltr" />
        <x-hr::field.input wire:model="form.personal_email" :label="__('hr_employees.fields.personal_email')" type="email" maxlength="255" dir="ltr" />
        <x-hr::field.input wire:model="form.whatsapp_work" :label="__('hr_employees.fields.whatsapp_work')" maxlength="255" dir="ltr" />
        <x-hr::field.input wire:model="form.telegram_work" :label="__('hr_employees.fields.telegram_work')" maxlength="255" dir="ltr" />
        <x-hr::field.input wire:model="form.facebook" :label="__('hr_employees.fields.facebook')" type="url" maxlength="255" dir="ltr" />
        <x-hr::field.input wire:model="form.instagram" :label="__('hr_employees.fields.instagram')" type="url" maxlength="255" dir="ltr" />
        <x-hr::field.input wire:model="form.linkedin" :label="__('hr_employees.fields.linkedin')" type="url" maxlength="255" dir="ltr" class="md:col-span-2" />
    </div>
</div>
