<x-ui.modal
    wire:model="showRiskModal"
    size="xl"
    :title="$editingRiskId === null ? __('risks.log_risk') : __('risks.edit_risk')"
    submit="saveRisk"
    close="closeRiskModal"
    required-note
>
    @if ($showRiskModal)
        <x-ui.form-section :title="__('common.section_details')" :fields="['name', 'riskLocationId', 'happened']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                <x-ui.form-input wire:model="name" :label="__('risks.risk_name')" maxlength="255" required autofocus class="@2xl/modal:col-span-2" />

                <x-ui.form-select wire:model="riskLocationId" :label="__('common.project')" :placeholder="__('common.select_a_project')" required>
                    @foreach ($this->locationOptions as $locationId => $locationLabel)
                        <option value="{{ $locationId }}">{{ $locationLabel }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-segmented
                    wire:model="happened"
                    :label="__('common.state')"
                    :options="[
                        ['value' => '0', 'label' => __('risks.potential_risk'), 'dot' => 'border border-secondary-light bg-transparent'],
                        ['value' => '1', 'label' => __('common.materialised'), 'dot' => 'bg-primary dark:bg-status-critical', 'test' => 'form-materialised-option'],
                    ]"
                />
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('risks.section_assessment')" :fields="['likelihood', 'severity', 'impact', 'solution']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                @foreach (['likelihood' => 'risks.likelihood', 'severity' => 'risks.severity'] as $ratingField => $ratingLabel)
                    <x-ui.form-segmented
                        wire:model="{{ $ratingField }}"
                        :label="__($ratingLabel)"
                        :options="[
                            ['value' => '', 'label' => __('risks.not_rated')],
                            ['value' => '1', 'label' => __('risks.rating_low'), 'test' => 'form-'.$ratingField.'-1'],
                            ['value' => '2', 'label' => __('risks.rating_medium'), 'test' => 'form-'.$ratingField.'-2'],
                            ['value' => '3', 'label' => __('risks.rating_high'), 'test' => 'form-'.$ratingField.'-3'],
                        ]"
                    />
                @endforeach
                <x-ui.form-textarea wire:model="impact" :label="__('common.impact')" required />
                <x-ui.form-textarea wire:model="solution" :label="__('common.mitigation')" />
            </div>
        </x-ui.form-section>
    @endif

    <x-slot:actions>
        <x-ui.button type="submit" tone="primary" data-test="save-risk-button">
            {{ $editingRiskId === null ? __('risks.log_risk') : __('common.save_changes') }}
        </x-ui.button>
    </x-slot:actions>
</x-ui.modal>

<x-ui.confirm-modal
    permanent
    wire:model="showDeleteModal"
    close="cancelDelete"
    :title="__('risks.delete_this_risk')"
    :message="__('risks.the_risk_and_its_mitigation_notes_are_removed_nothing_else_i')"
    confirm="deleteRisk"
    :confirm-label="__('risks.delete_risk')"
    confirm-test="confirm-delete-risk"
/>
