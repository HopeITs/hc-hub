{{--
    The create / edit modal of the licences register. Included by
    ⚡index.blade.php; reads $this->form, $showLicenseModal, $editingLicenseId
    and the computed option lists. The body renders only while the modal is
    open. The key field is never pre-filled: on edit it is a "new key" field
    and leaving it empty keeps the stored key. In edit mode a History block
    lists the licence's activity (key replaced / revealed, with no value).
--}}
<x-ui.modal
    wire:model="showLicenseModal"
    size="lg"
    :title="$editingLicenseId === null ? __('inventory.licenses.form.create_title') : __('inventory.licenses.form.edit_title')"
    :description="__('inventory.licenses.form.description')"
    submit="saveLicense"
    close="closeLicense"
    required-note
>
    @if ($showLicenseModal)
        <x-ui.form-section :title="__('inventory.licenses.form.sections.licence')" :hint="__('inventory.licenses.form.sections.licence_hint')" :fields="['form.product', 'form.type', 'form.license_key', 'form.expires_at']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                <x-ui.form-input wire:model="form.product" :label="__('inventory.licenses.form.fields.product')" maxlength="100" required autofocus data-test="license-product" />
                <x-ui.form-input wire:model="form.type" :label="__('inventory.licenses.form.fields.type')" maxlength="50" />

                <x-ui.form-input
                    wire:model="form.license_key"
                    :label="$editingLicenseId === null ? __('inventory.licenses.form.fields.license_key') : __('inventory.licenses.form.fields.license_key_new')"
                    :help="$editingLicenseId === null ? null : __('inventory.licenses.form.help.key_keep')"
                    :required="$editingLicenseId === null"
                    maxlength="2000"
                    dir="ltr"
                    autocomplete="off"
                    spellcheck="false"
                    class="@2xl/modal:col-span-2"
                    data-test="license-key"
                />

                <x-ui.form-input wire:model="form.expires_at" :label="__('inventory.licenses.form.fields.expires_at')" type="date" dir="ltr" />
                <flux:checkbox wire:model="form.is_needed" :label="__('inventory.licenses.form.fields.is_needed')" class="self-end" />
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('inventory.licenses.form.sections.place')" :hint="__('inventory.licenses.form.sections.place_hint')" :fields="['form.city_id', 'form.program_id', 'form.asset_id', 'form.holder_kind', 'form.employee_id', 'form.holder_label']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                @if (count($this->cityOptions) === 1)
                    <div class="flex flex-col gap-1" data-test="single-city">
                        <span class="type-label">{{ __('inventory.licenses.form.fields.city_id') }}</span>
                        <span dir="auto">{{ array_values($this->cityOptions)[0] }}</span>
                    </div>
                @else
                    <x-ui.form-select wire:model.live="form.city_id" :label="__('inventory.licenses.form.fields.city_id')" :placeholder="__('common.select')" :required="$this->cityRequired">
                        <option value="">—</option>
                        @foreach ($this->cityOptions as $cityId => $cityName)
                            <option value="{{ $cityId }}">{{ $cityName }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif

                <x-ui.form-select wire:model="form.program_id" :label="__('inventory.licenses.form.fields.program_id')" :placeholder="__('common.select')">
                    <option value="">—</option>
                    @foreach ($this->programOptions as $programId => $programName)
                        <option value="{{ $programId }}">{{ $programName }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-select wire:model="form.asset_id" :label="__('inventory.licenses.form.fields.asset_id')" :help="__('inventory.licenses.form.help.asset')" :placeholder="__('common.select')" class="@2xl/modal:col-span-2">
                    <option value="">—</option>
                    @foreach ($this->assetOptions as $assetId => $assetTag)
                        <option value="{{ $assetId }}">{{ $assetTag }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-segmented
                    wire:model.live="form.holder_kind"
                    :label="__('inventory.licenses.form.fields.holder_kind')"
                    :options="[
                        ['value' => 'none', 'label' => __('inventory.licenses.holder.none'), 'test' => 'holder-none'],
                        ['value' => 'employee', 'label' => __('inventory.licenses.holder.employee'), 'test' => 'holder-employee'],
                        ['value' => 'label', 'label' => __('inventory.licenses.holder.label'), 'test' => 'holder-label'],
                    ]"
                    class="@2xl/modal:col-span-2"
                />

                @if (($form['holder_kind'] ?? 'none') === 'employee')
                    <x-ui.form-select wire:model="form.employee_id" :label="__('inventory.licenses.form.fields.employee_id')" :placeholder="__('common.select')" required employees class="@2xl/modal:col-span-2" />
                @elseif (($form['holder_kind'] ?? 'none') === 'label')
                    <x-ui.form-input wire:model="form.holder_label" :label="__('inventory.licenses.form.fields.holder_label')" maxlength="150" required class="@2xl/modal:col-span-2" />
                @endif
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('inventory.licenses.form.sections.notes')" :hint="__('inventory.licenses.form.sections.notes_hint')" :optional="true" :fields="['form.notes']">
            <x-ui.form-textarea wire:model="form.notes" :label="__('inventory.licenses.form.fields.notes')" rows="3" />
        </x-ui.form-section>

        @if ($editingLicenseId !== null)
            <div class="mt-2" data-test="license-history">
                <h3 class="type-label mb-2">{{ __('inventory.licenses.history') }}</h3>
                <livewire:activity.timeline :subjects="['inventory_license' => [$editingLicenseId]]" :key="'license-activity-'.$editingLicenseId" />
            </div>
        @endif
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="save-license">{{ __('inventory.licenses.form.save') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
