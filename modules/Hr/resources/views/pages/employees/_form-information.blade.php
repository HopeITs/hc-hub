{{-- The employee form's Profile section, laid out as HR's personal tab: photo, then heading-led groups split by dividers. --}}
@use('Modules\Hr\Enums\Gender')
@use('Modules\Hr\Enums\MaritalStatus')
@use('Modules\Hr\Enums\Nationality')
@use('Modules\Hr\Models\Employee')
@use('Modules\Hr\Support\Employees\EnumLabel')
<div @class(['hidden' => $activeTab !== 'information']) data-tab-panel="information">
    <div class="mb-8 flex flex-col gap-4 border-b border-line pb-8 sm:flex-row sm:items-center">
        <x-ui.avatar :src="$photo?->isPreviewable() ? $photo->temporaryUrl() : ($saved ? Employee::photoUrl($employeeId) : null)" class="size-24 shrink-0 rounded-full border-[1.5px] border-line-strong" />
        <x-ui.form-file wire:model="photo" :label="__('hr_employees.fields.photo')" accept=".jpg,.jpeg,.png,.webp" types="JPG, PNG, WEBP" max-size="4 MB" class="min-w-0 flex-1" />
    </div>

    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.general_info') }}</x-hr::field.heading>
        <div class="grid gap-x-6 gap-y-3 md:col-span-2 md:grid-cols-2 xl:grid-cols-4">
            <x-hr::field.input wire:model="form.first_name_ar" :label="__('hr_employees.fields.first_name_ar')" maxlength="255" required dir="rtl" />
            <x-hr::field.input wire:model="form.last_name_ar" :label="__('hr_employees.fields.last_name_ar')" maxlength="255" required dir="rtl" />
            <x-hr::field.input wire:model="form.first_name_en" :label="__('hr_employees.fields.first_name_en')" maxlength="255" required dir="ltr" />
            <x-hr::field.input wire:model="form.last_name_en" :label="__('hr_employees.fields.last_name_en')" maxlength="255" required dir="ltr" />
        </div>
        <div class="grid gap-x-6 gap-y-3 md:grid-cols-2">
            <x-hr::field.input wire:model="form.actual_dob" :label="__('hr_employees.fields.actual_dob')" :hint="__('hr_employees.form.actual_dob_help')" type="date" />
            <x-hr::field.select wire:model="form.city_id" :label="__('common.city')" :placeholder="__('common.select')" required :disabled="count($cities) === 1">
                @foreach ($cities as $cityId => $cityName)
                    <option value="{{ $cityId }}">{{ $cityName }}</option>
                @endforeach
            </x-hr::field.select>
        </div>
        <div class="grid gap-x-6 gap-y-3 md:grid-cols-2">
            <fieldset aria-describedby="hr-gender-error">
                <legend class="hr-label">{{ __('hr_employees.fields.gender') }}<span class="ms-1 text-status-critical" aria-hidden="true">*</span><span class="sr-only">({{ __('common.required') }})</span></legend>
                <div class="flex flex-wrap gap-x-6">
                    @foreach (EnumLabel::options(Gender::class) as $value => $label)
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 text-body font-medium text-ink">
                            <input type="radio" wire:model="form.gender" value="{{ $value }}" class="hr-check rounded-full" aria-invalid="{{ $errors->has('form.gender') ? 'true' : 'false' }}">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                <x-hr::field.error name="form.gender" id="hr-gender-error" />
            </fieldset>
            <x-hr::field.input wire:model="form.joined_at" :label="__('hr_employees.fields.joined_at')" type="date" />
        </div>
        <x-hr::field.select wire:model="form.marital_status" :label="__('hr_employees.fields.marital_status')" :placeholder="__('common.select')" required>
            @foreach (EnumLabel::options(MaritalStatus::class) as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </x-hr::field.select>
        <x-hr::field.input wire:model="form.children" :label="__('hr_employees.fields.children')" type="number" min="0" step="1" />
        <x-hr::field.input wire:model="form.address_ar" :label="__('hr_employees.fields.address_ar')" dir="rtl" />
        <x-hr::field.input wire:model="form.address_en" :label="__('hr_employees.fields.address_en')" dir="ltr" />
    </div>

    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.family_and_identity') }}</x-hr::field.heading>
        <div class="grid gap-x-6 gap-y-3 md:grid-cols-2">
            <x-hr::field.input wire:model="form.father_name_ar" :label="__('hr_employees.fields.father_name_ar')" maxlength="255" required dir="rtl" />
            <x-hr::field.input wire:model="form.father_name_en" :label="__('hr_employees.fields.father_name_en')" maxlength="255" required dir="ltr" />
        </div>
        <div class="grid gap-x-6 gap-y-3 md:grid-cols-2">
            <x-hr::field.input wire:model="form.mother_name_ar" :label="__('hr_employees.fields.mother_name_ar')" maxlength="255" required dir="rtl" />
            <x-hr::field.input wire:model="form.mother_name_en" :label="__('hr_employees.fields.mother_name_en')" maxlength="255" required dir="ltr" />
        </div>
        <x-hr::field.input wire:model="form.dob" :label="__('hr_employees.fields.dob')" type="date" />
        <x-hr::field.select wire:model.live="form.nationality" :label="__('hr_employees.fields.nationality')" :placeholder="__('common.select')">
            @foreach (EnumLabel::options(Nationality::class) as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </x-hr::field.select>
        <x-hr::field.input wire:model="form.national_number" :label="__('hr_employees.fields.national_number')" maxlength="255" required dir="ltr" inputmode="numeric" />
        <div class="grid gap-x-6 gap-y-3 md:grid-cols-2">
            <x-hr::field.input wire:model="form.pob_ar" :label="__('hr_employees.fields.pob_ar')" maxlength="255" dir="rtl" />
            <x-hr::field.input wire:model="form.pob_en" :label="__('hr_employees.fields.pob_en')" maxlength="255" dir="ltr" />
        </div>
        <x-hr::field.input wire:model="form.civil_registry_office" :label="__('hr_employees.fields.civil_registry_office')" maxlength="255" />
        <x-hr::field.input wire:model="form.civil_registry_number" :label="__('hr_employees.fields.civil_registry_number')" maxlength="255" dir="ltr" />
    </div>

    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.membership') }}</x-hr::field.heading>
        <div class="md:col-span-2">
            <x-hr::field.check wire:model.live="isBoardMember" :label="__('hr_employees.fields.is_board_member')" data-test="board-member" />
        </div>
        @if ($isBoardMember)
            <x-hr::field.input wire:model="form.board_member_started_at" :label="__('hr_employees.fields.board_member_started_at')" type="date" />
            <x-hr::field.input wire:model="form.board_member_end_at" :label="__('hr_employees.fields.board_member_end_at')" type="date" />
        @endif
    </div>

    <div class="hr-section md:grid-cols-2">
        <x-hr::field.heading>{{ __('hr_employees.form.skills_and_interests') }}</x-hr::field.heading>
        <x-hr::field.input wire:model="form.skills" :label="__('hr_employees.fields.skills')" :hint="__('hr_employees.profile.tags_help')" maxlength="255" />
        <x-hr::field.input wire:model="form.interests" :label="__('hr_employees.fields.interests')" :hint="__('hr_employees.profile.tags_help')" maxlength="255" />
    </div>
</div>
