{{--
    The asset form's location group. On create: city (hidden when the user has
    one), center of that city, program. On edit: tag, city, center, status and
    holder as read-only facts, plus the program. Included by ⚡form.blade.php
    with $grid, $isEdit and $record.
--}}
<x-ui.form-section :title="__('inventory.assets.form.sections.location')" :hint="__('inventory.assets.form.sections.location_hint')" :fields="['form.city_id', 'form.center_id', 'form.program_id']">
    @if ($isEdit && $record !== null)
        <dl class="{{ $grid }} mb-3" data-test="asset-facts">
            <div class="flex flex-col gap-1">
                <dt class="type-label">{{ __('inventory.assets.form.fields.tag') }}</dt>
                <dd class="font-semibold" dir="ltr">{{ $record->asset_tag }}</dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="type-label">{{ __('inventory.assets.form.fields.city_id') }}</dt>
                <dd dir="auto">{{ $record->city->name }}</dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="type-label">{{ __('inventory.assets.form.fields.center_id') }}</dt>
                <dd dir="auto">{{ $record->center?->name ?? '—' }}</dd>
            </div>
            <div class="flex flex-col items-start gap-1">
                <dt class="type-label">{{ __('inventory.assets.form.fields.status') }}</dt>
                <dd><x-inventory::status-badge :status="$record->status" /></dd>
            </div>
            <div class="flex flex-col gap-1">
                <dt class="type-label">{{ __('inventory.assets.form.fields.holder') }}</dt>
                <dd dir="auto">{{ \Modules\Inventory\Support\AssetHolder::name($record) ?: '—' }}</dd>
            </div>
        </dl>
        <p class="mb-3 text-sm text-secondary-medium dark:text-ink-muted">{{ __('inventory.assets.form.help.fixed_location') }}</p>
    @endif

    <div class="{{ $grid }}">
        @unless ($isEdit)
            @if (count($this->cityOptions) === 1)
                <div class="flex flex-col gap-1" data-test="single-city">
                    <span class="type-label">{{ __('inventory.assets.form.fields.city_id') }}</span>
                    <span dir="auto">{{ array_values($this->cityOptions)[0] }}</span>
                </div>
            @else
                <x-ui.form-select wire:model.live="form.city_id" :label="__('inventory.assets.form.fields.city_id')" :placeholder="__('common.select')" required>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.form-select>
            @endif

            <x-ui.form-select wire:model="form.center_id" :label="__('inventory.assets.form.fields.center_id')" :placeholder="__('common.select')">
                <option value="">—</option>
                @foreach ($this->centerOptions as $centerId => $centerName)
                    <option value="{{ $centerId }}">{{ $centerName }}</option>
                @endforeach
            </x-ui.form-select>
        @endunless

        <x-ui.form-select wire:model="form.program_id" :label="__('inventory.assets.form.fields.program_id')" :help="$isEdit ? null : __('inventory.assets.form.help.program_code')" :placeholder="__('common.select')">
            <option value="">—</option>
            @foreach ($this->programOptions as $programId => $programName)
                <option value="{{ $programId }}">{{ $programName }}</option>
            @endforeach
        </x-ui.form-select>
    </div>
</x-ui.form-section>
