{{--
    The asset show page's custody dialogs (I07): hand over, take back and
    report. Opened from the header menu; each body renders only while its
    flag is on. Included by ⚡show.blade.php with $record, $holder and
    $reportTargets. The employee picker searches on the server
    (employeeResults); centers and departments are short picker lists.
--}}
@use('Modules\Inventory\Enums\AssetCondition')
@use('Modules\Inventory\Enums\AssetStatus')
@use('Modules\Inventory\Enums\HolderType')
@use('Modules\Inventory\Support\CustodyOptions')

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $conditions = array_map(fn (AssetCondition $condition): array => ['value' => $condition->value, 'label' => $condition->label()], AssetCondition::cases());
@endphp

<x-ui.modal wire:model="showAssignModal" size="md" :title="__('inventory.custody.assign.title')" :description="__('inventory.custody.assign.description')" submit="assignAsset" close="closeAssign" data-test="assign-modal">
    @if ($showAssignModal)
        @php
            $holderType = HolderType::tryFrom($assignForm['holder_type']) ?? HolderType::Employee;
            $holderTypes = array_map(fn (HolderType $type): array => ['value' => $type->value, 'label' => $type->label(), 'test' => 'holder-type-'.$type->value], CustodyOptions::HolderTypes);
            $results = $this->employeeResults;
            $chosen = $this->chosenEmployeeName;
        @endphp

        <div class="flex flex-col gap-4">
            @error('assign')
                <x-ui.alert tone="danger" data-test="assign-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-segmented wire:model.live="assignForm.holder_type" :label="__('inventory.custody.fields.holder_type')" :options="$holderTypes" required />

            @if ($holderType === HolderType::Employee)
                <div class="flex flex-col gap-2" wire:key="assign-holder-employee">
                    <x-ui.form-input
                        variant="search"
                        wire:model.live.debounce.300ms="holderSearch"
                        :label="__('inventory.custody.fields.employee_search')"
                        :help="__('inventory.custody.search.hint')"
                        autocomplete="off"
                        maxlength="100"
                        data-test="holder-search"
                    />

                    @if ($chosen !== null)
                        <p class="text-sm" data-test="holder-chosen"><span class="font-medium">{{ __('inventory.custody.fields.employee') }}:</span> <span dir="auto">{{ $chosen }}</span></p>
                    @endif

                    @if (trim($holderSearch) !== '')
                        @if ($results === [])
                            <p class="text-sm {{ $muted }}" data-test="holder-no-match">{{ __('inventory.custody.search.none') }}</p>
                        @else
                            <ul class="flex flex-col gap-2" aria-label="{{ __('inventory.custody.fields.employee') }}">
                                @foreach ($results as $employeeId => $employeeName)
                                    <li wire:key="holder-option-{{ $employeeId }}">
                                        <x-ui.option-card
                                            icon="user"
                                            :title="$employeeName"
                                            :selected="(string) $employeeId === $assignForm['holder_id']"
                                            wire:click="chooseEmployee({{ $employeeId }})"
                                            data-test="holder-option-{{ $employeeId }}"
                                        />
                                    </li>
                                @endforeach
                            </ul>

                            @if (count($results) >= CustodyOptions::SearchLimit)
                                <p class="text-sm {{ $muted }}">{{ __('inventory.custody.search.more', ['count' => CustodyOptions::SearchLimit]) }}</p>
                            @endif
                        @endif
                    @endif

                    @error('assignForm.holder_id')
                        <p class="text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
                    @enderror
                </div>
            @else
                <x-ui.form-select
                    wire:key="assign-holder-{{ $holderType->value }}"
                    wire:model="assignForm.holder_id"
                    :label="__('inventory.custody.fields.'.$holderType->value)"
                    :placeholder="__('common.select')"
                    required
                    data-test="holder-select"
                >
                    @foreach ($this->holderOptions as $optionId => $optionName)
                        <option value="{{ $optionId }}">{{ $optionName }}</option>
                    @endforeach
                </x-ui.form-select>
            @endif

            <x-ui.form-segmented wire:model="assignForm.condition" :label="__('inventory.custody.fields.condition')" :options="$conditions" required />

            <x-ui.form-textarea wire:model="assignForm.notes" :label="__('inventory.custody.fields.notes')" :help="__('inventory.custody.assign.notes_help')" rows="3" maxlength="2000" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="assign-submit">{{ __('inventory.custody.assign.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showReturnModal" size="md" :title="__('inventory.custody.return.title')" :description="__('inventory.custody.return.description')" submit="returnAsset" close="closeReturn" data-test="return-modal">
    @if ($showReturnModal)
        <div class="flex flex-col gap-4">
            @error('return')
                <x-ui.alert tone="danger" data-test="return-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <p class="text-sm"><span class="font-medium">{{ __('inventory.custody.return.from') }}:</span> <span dir="auto">{{ $holder !== '' ? $holder : '—' }}</span></p>

            <x-ui.form-segmented wire:model.live="returnForm.condition" :label="__('inventory.custody.fields.condition_in')" :options="$conditions" required />

            @if ($returnForm['condition'] === AssetCondition::Poor->value)
                <flux:checkbox wire:model="returnForm.mark_broken" :label="__('inventory.custody.return.mark_broken')" :description="__('inventory.custody.return.mark_broken_help')" data-test="return-mark-broken" />
            @endif

            @error('returnForm.mark_broken')
                <p class="text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
            @enderror

            <x-ui.form-textarea wire:model="returnForm.notes" :label="__('inventory.custody.fields.notes')" rows="3" maxlength="2000" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="return-submit">{{ __('inventory.custody.return.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.modal wire:model="showReportModal" size="md" :title="__('inventory.custody.report.title')" :description="__('inventory.custody.report.description')" submit="reportCondition" close="closeReport" data-test="report-modal">
    @if ($showReportModal)
        @php
            $targets = array_map(fn (AssetStatus $target): array => ['value' => $target->value, 'label' => CustodyOptions::targetLabel($record->status, $target), 'test' => 'report-target-'.$target->value], $reportTargets);
        @endphp

        <div class="flex flex-col gap-4">
            @error('report')
                <x-ui.alert tone="danger" data-test="report-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <x-ui.form-segmented wire:model="reportForm.target" :label="__('inventory.custody.fields.target')" :options="$targets" required />

            <x-ui.form-textarea wire:model="reportForm.note" :label="__('inventory.custody.fields.note')" rows="3" maxlength="2000" />
        </div>
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="report-submit">{{ __('inventory.custody.report.submit') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
