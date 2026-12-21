{{--
    The asset form's identity group: category (live: it decides the serial rule
    and the specs block), brand, model, serial number, condition. Included by
    ⚡form.blade.php with $grid and $category.
--}}
@use('Modules\Inventory\Enums\AssetCondition')

<x-ui.form-section :title="__('inventory.assets.form.sections.identity')" :hint="__('inventory.assets.form.sections.identity_hint')" :fields="['form.category_id', 'form.brand', 'form.model', 'form.serial_number', 'form.condition']">
    <div class="{{ $grid }}">
        <x-ui.form-select wire:model.live="form.category_id" :label="__('inventory.assets.form.fields.category_id')" :placeholder="__('common.select')" required>
            @foreach ($this->categoryOptions as $categoryId => $categoryName)
                <option value="{{ $categoryId }}">{{ $categoryName }}</option>
            @endforeach
        </x-ui.form-select>
        <x-ui.form-input wire:model="form.brand" :label="__('inventory.assets.form.fields.brand')" maxlength="255" dir="auto" />
        <x-ui.form-input wire:model="form.model" :label="__('inventory.assets.form.fields.model')" maxlength="255" dir="auto" />
        <x-ui.form-input
            wire:model="form.serial_number"
            :label="__('inventory.assets.form.fields.serial_number')"
            :help="$category?->requires_serial ? __('inventory.assets.form.help.serial_required') : null"
            :required="$category?->requires_serial === true"
            maxlength="255"
            dir="ltr"
        />
        @if ($this->duplicateUrl !== null)
            <p class="text-sm" data-test="duplicate-serial-link">
                <a class="font-semibold underline" href="{{ $this->duplicateUrl }}" wire:navigate>{{ __('inventory.assets.form.open_duplicate') }}</a>
            </p>
        @endif
        <x-ui.form-select wire:model="form.condition" :label="__('inventory.assets.form.fields.condition')" required>
            @foreach (AssetCondition::cases() as $condition)
                <option value="{{ $condition->value }}">{{ $condition->label() }}</option>
            @endforeach
        </x-ui.form-select>
    </div>
</x-ui.form-section>
