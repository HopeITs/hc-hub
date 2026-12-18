{{--
    The "Report a problem" dialog of "My equipment": broken or missing, with a
    note. Included by ⚡index.blade.php; the body renders only while the dialog
    is open and the asset is still the employee's.
--}}
@use('Modules\Inventory\Enums\AssetStatus')
@use('Modules\Inventory\Support\CustodyOptions')

<x-ui.modal wire:model="showReportModal" size="md" :title="__('inventory.mine.report.title')" :description="__('inventory.mine.report.description')" submit="reportProblem" close="closeReport" data-test="report-modal">
    @if ($showReportModal && ($reportAsset = $this->reportAsset) !== null)
        @php
            $targets = collect(CustodyOptions::problemTargets($reportAsset->status))
                ->map(fn (AssetStatus $target): array => ['value' => $target->value, 'label' => CustodyOptions::targetLabel($reportAsset->status, $target), 'test' => 'report-target-'.$target->value])
                ->values()
                ->all();
        @endphp

        <div class="flex flex-col gap-4">
            <p class="font-mono font-bold"><bdi>{{ $reportAsset->asset_tag }}</bdi></p>

            @error('report')
                <x-ui.alert tone="danger" data-test="report-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-segmented wire:model="reportForm.target" :label="__('inventory.custody.fields.target')" :options="$targets" required />

            <x-ui.form-textarea wire:model="reportForm.note" :label="__('inventory.custody.fields.note')" rows="3" maxlength="2000" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="report-submit" target="reportProblem">{{ __('inventory.mine.report.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
