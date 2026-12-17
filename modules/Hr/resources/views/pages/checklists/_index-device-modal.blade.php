{{--
    The "pick a device" dialog of the deliver list (I09): one shared dialog
    for every row, opened by openDevicePicker(id). The body renders only while
    the flag is on; the results come from the equipment register on the server
    (deviceResults), never from the browser. Included by ⚡index.blade.php.
--}}
@use('Modules\Hr\Support\Checklists\EquipmentRegister')

<x-ui.modal wire:model="showDeviceModal" size="md" :title="__('hr_checklists.device.title')" :description="__('hr_checklists.device.description')" close="closeDevicePicker" data-test="device-modal">
    @if ($showDeviceModal)
        @php
            $results = $this->deviceResults;
        @endphp

        <div class="flex flex-col gap-3">
            @error('device')
                <x-ui.alert tone="danger" data-test="device-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-input
                variant="search"
                wire:model.live.debounce.300ms="deviceSearch"
                :label="__('hr_checklists.device.search')"
                :help="__('hr_checklists.device.hint')"
                autocomplete="off"
                maxlength="100"
                data-test="device-search"
            />

            <div wire:loading.delay wire:target="deviceSearch" class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('common.loading') }}</div>

            @if ($results === [])
                <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="device-no-match">{{ __('hr_checklists.device.none') }}</p>
            @else
                <ul class="flex flex-col gap-2" aria-label="{{ __('hr_checklists.device.chosen') }}">
                    @foreach ($results as $device)
                        <li wire:key="device-option-{{ $device['id'] }}">
                            <x-ui.option-card
                                icon="computer-desktop"
                                :title="$device['tag']"
                                :description="$device['label']"
                                wire:click="chooseDevice({{ $device['id'] }})"
                                data-test="device-option-{{ $device['id'] }}"
                            />
                        </li>
                    @endforeach
                </ul>

                @if (count($results) >= EquipmentRegister::ResultLimit)
                    <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('hr_checklists.device.more', ['count' => EquipmentRegister::ResultLimit]) }}</p>
                @endif
            @endif
        </div>
    @endif
</x-ui.modal>
