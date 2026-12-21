{{--
    The "Start audit" dialog. Included by ⚡index.blade.php; reads
    $showStartModal, $startForm and the cityOptions / centerOptions computeds.
    The body renders only while the dialog is open.
--}}
<x-ui.modal
    wire:model="showStartModal"
    size="md"
    :title="__('inventory.audits.start.title')"
    :description="__('inventory.audits.start.description')"
    submit="startAudit"
    close="closeStart"
    required-note
    data-test="start-modal"
>
    @if ($showStartModal)
        <div class="flex flex-col gap-4">
            @error('start')
                <x-ui.alert tone="danger" data-test="start-refusal">{{ $message }}</x-ui.alert>
            @enderror

            @if (count($this->cityOptions) === 1)
                <div class="flex flex-col gap-1" data-test="single-city">
                    <span class="type-label">{{ __('inventory.audits.start.city') }}</span>
                    <span dir="auto">{{ array_values($this->cityOptions)[0] }}</span>
                </div>
            @else
                <x-ui.form-select wire:model.live="startForm.city_id" :label="__('inventory.audits.start.city')" :placeholder="__('common.select')" required data-test="start-city">
                    <option value="">—</option>
                    @foreach ($this->cityOptions as $cityId => $cityName)
                        <option value="{{ $cityId }}">{{ $cityName }}</option>
                    @endforeach
                </x-ui.form-select>
            @endif

            <x-ui.form-select wire:model="startForm.center_id" :label="__('inventory.audits.start.center')" :help="__('inventory.audits.start.center_help')" :placeholder="__('inventory.audits.whole_city')" data-test="start-center">
                <option value="">{{ __('inventory.audits.whole_city') }}</option>
                @foreach ($this->centerOptions as $centerId => $centerName)
                    <option value="{{ $centerId }}">{{ $centerName }}</option>
                @endforeach
            </x-ui.form-select>
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="start-submit">{{ __('inventory.audits.start.button') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
