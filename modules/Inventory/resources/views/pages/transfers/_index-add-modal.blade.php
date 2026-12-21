{{--
    The "Add to transfer" modal. Included by ⚡index.blade.php; opened by mount()
    from `?add=` once every id was checked. The body renders only while the modal
    is open. Reads $addIds (locked), $addForm and the computed option lists.
--}}
<x-ui.modal wire:model="showAddModal" size="md" :title="__('inventory.transfers.add.title')" :description="__('inventory.transfers.add.description')" submit="submitAdd" close="closeAdd" data-test="add-transfer-modal">
    @if ($showAddModal)
        @php
            $muted = 'text-secondary-medium dark:text-ink-muted';
            $drafts = $this->draftOptions;
            $modes = [
                ['value' => 'new', 'label' => __('inventory.transfers.add.mode_new'), 'test' => 'mode-new'],
                ['value' => 'existing', 'label' => __('inventory.transfers.add.mode_existing'), 'test' => 'mode-existing'],
            ];
        @endphp

        <div class="flex flex-col gap-4">
            @error('add')
                <x-ui.alert tone="danger" data-test="add-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <div>
                <h3 class="type-label mb-1">{{ __('inventory.transfers.add.assets', ['count' => count($addIds)]) }}</h3>
                <ul class="flex flex-wrap gap-1.5" data-test="add-assets">
                    @foreach ($this->addAssets as $asset)
                        <li wire:key="add-asset-{{ $asset->id }}"><x-tag><span dir="ltr">{{ $asset->asset_tag }}</span></x-tag></li>
                    @endforeach
                </ul>
            </div>

            <x-ui.form-segmented wire:model.live="addForm.mode" :label="__('inventory.transfers.add.mode')" :options="$modes" />

            @if ($addForm['mode'] === 'existing')
                @if ($drafts->isEmpty())
                    <p class="text-sm {{ $muted }}" data-test="no-drafts">{{ __('inventory.transfers.add.no_drafts') }}</p>
                @else
                    <x-ui.form-select wire:model="addForm.transfer_id" :label="__('inventory.transfers.add.mode_existing')" :placeholder="__('common.select')" required>
                        <option value="">—</option>
                        @foreach ($drafts as $draft)
                            <option value="{{ $draft->id }}">{{ $draft->reference }} · {{ $draft->toCity->name }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif
            @else
                <x-ui.form-select wire:model.live="addForm.to_city_id" :label="__('inventory.transfers.add.to_city')" :placeholder="__('common.select')" required>
                    <option value="">—</option>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.form-select>

                @if ($this->toCenterOptions !== [])
                    <x-ui.form-select wire:model="addForm.to_center_id" :label="__('inventory.transfers.add.to_center')" :placeholder="__('inventory.transfers.add.no_center')">
                        <option value="">{{ __('inventory.transfers.add.no_center') }}</option>
                        @foreach ($this->toCenterOptions as $centerId => $centerName)
                            <option value="{{ $centerId }}">{{ $centerName }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif

                @if ($this->fromCenterOptions !== [])
                    <x-ui.form-select wire:model="addForm.from_center_id" :label="__('inventory.transfers.add.from_center')" :placeholder="__('inventory.transfers.add.any_center')">
                        <option value="">{{ __('inventory.transfers.add.any_center') }}</option>
                        @foreach ($this->fromCenterOptions as $centerId => $centerName)
                            <option value="{{ $centerId }}">{{ $centerName }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif

                <x-ui.form-textarea wire:model="addForm.notes" :label="__('inventory.transfers.add.notes')" maxlength="2000" />
            @endif
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="submit-add">{{ __('inventory.transfers.add.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
