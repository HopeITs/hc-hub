{{--
    The create / edit modal of the SIM register. Included by ⚡index.blade.php;
    reads $this->form, $showLineModal, $editingLineId and the computed option
    lists. The body renders only while the modal is open. The operator is
    derived from the number and shown read-only; in edit mode a History block
    lists the line's activity.
--}}
<x-ui.modal
    wire:model="showLineModal"
    size="lg"
    :title="$editingLineId === null ? __('inventory.sims.form.create_title') : __('inventory.sims.form.edit_title')"
    :description="__('inventory.sims.form.description')"
    submit="saveLine"
    close="closeLine"
    required-note
>
    @if ($showLineModal)
        <x-ui.form-section :title="__('inventory.sims.form.sections.line')" :hint="__('inventory.sims.form.sections.line_hint')" :fields="['form.number', 'form.status', 'form.account_name', 'form.plan_id']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                <x-ui.form-input wire:model.live.blur="form.number" :label="__('inventory.sims.form.fields.number')" :help="__('inventory.sims.form.help.number')" maxlength="30" inputmode="tel" dir="ltr" required autofocus data-test="line-number" />

                <div class="flex flex-col gap-1" data-test="line-operator">
                    <span class="type-label">{{ __('inventory.sims.form.fields.operator') }}</span>
                    <span>{{ $this->formOperator === null ? '—' : __('inventory.sims.operators.'.$this->formOperator) }}</span>
                    <span class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('inventory.sims.form.help.operator') }}</span>
                </div>

                <x-ui.form-select wire:model="form.status" :label="__('inventory.sims.form.fields.status')" required>
                    @foreach (\Modules\Inventory\Enums\SimStatus::cases() as $statusCase)
                        <option value="{{ $statusCase->value }}">{{ $statusCase->label() }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-select wire:model="form.plan_id" :label="__('inventory.sims.form.fields.plan_id')" :help="__('inventory.sims.form.help.plan')" :placeholder="__('common.select')">
                    <option value="">—</option>
                    @foreach ($this->formPlanOptions as $planId => $planName)
                        <option value="{{ $planId }}">{{ $planName }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-input wire:model="form.account_name" :label="__('inventory.sims.form.fields.account_name')" maxlength="150" class="@2xl/modal:col-span-2" />
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('inventory.sims.form.sections.place')" :hint="__('inventory.sims.form.sections.place_hint')" :fields="['form.city_id', 'form.center_id', 'form.holder_kind', 'form.employee_id', 'form.holder_label']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                @if (count($this->cityOptions) === 1)
                    <div class="flex flex-col gap-1" data-test="single-city">
                        <span class="type-label">{{ __('inventory.sims.form.fields.city_id') }}</span>
                        <span dir="auto">{{ array_values($this->cityOptions)[0] }}</span>
                    </div>
                @else
                    <x-ui.form-select wire:model.live="form.city_id" :label="__('inventory.sims.form.fields.city_id')" :placeholder="__('common.select')" :required="$this->cityRequired">
                        <option value="">—</option>
                        @foreach ($this->cityOptions as $cityId => $cityName)
                            <option value="{{ $cityId }}">{{ $cityName }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif

                <x-ui.form-select wire:model="form.center_id" :label="__('inventory.sims.form.fields.center_id')" :placeholder="__('common.select')">
                    <option value="">—</option>
                    @foreach ($this->centerOptions as $centerId => $centerName)
                        <option value="{{ $centerId }}">{{ $centerName }}</option>
                    @endforeach
                </x-ui.form-select>

                <x-ui.form-segmented
                    wire:model.live="form.holder_kind"
                    :label="__('inventory.sims.form.fields.holder_kind')"
                    :options="[
                        ['value' => 'none', 'label' => __('inventory.sims.holder.none'), 'test' => 'holder-none'],
                        ['value' => 'employee', 'label' => __('inventory.sims.holder.employee'), 'test' => 'holder-employee'],
                        ['value' => 'label', 'label' => __('inventory.sims.holder.label'), 'test' => 'holder-label'],
                    ]"
                    class="@2xl/modal:col-span-2"
                />

                @if (($form['holder_kind'] ?? 'none') === 'employee')
                    <x-ui.form-select wire:model="form.employee_id" :label="__('inventory.sims.form.fields.employee_id')" :placeholder="__('common.select')" required employees class="@2xl/modal:col-span-2" />
                @elseif (($form['holder_kind'] ?? 'none') === 'label')
                    <x-ui.form-input wire:model="form.holder_label" :label="__('inventory.sims.form.fields.holder_label')" maxlength="150" required class="@2xl/modal:col-span-2" />
                @endif
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="__('inventory.sims.form.sections.account')" :hint="__('inventory.sims.form.sections.account_hint')" :optional="true" :fields="['form.credit_limit', 'form.balance', 'form.notes']">
            <div class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2">
                <x-ui.form-input wire:model="form.credit_limit" :label="__('inventory.sims.form.fields.credit_limit')" type="number" step="0.01" min="0" dir="ltr" />
                <x-ui.form-input wire:model="form.balance" :label="__('inventory.sims.form.fields.balance')" type="number" step="0.01" dir="ltr" />
                <x-ui.form-textarea wire:model="form.notes" :label="__('inventory.sims.form.fields.notes')" rows="3" class="@2xl/modal:col-span-2" />
            </div>
        </x-ui.form-section>

        @if ($editingLineId !== null)
            <div class="mt-2" data-test="line-history">
                <h3 class="type-label mb-2">{{ __('inventory.sims.history') }}</h3>
                <livewire:activity.timeline :subjects="['inventory_sim_line' => [$editingLineId]]" :key="'sim-line-activity-'.$editingLineId" />
            </div>
        @endif
    @endif

    <x-slot:actions>
        <x-button type="submit" variant="primary" data-test="save-line">{{ __('inventory.sims.form.save') }}</x-button>
    </x-slot:actions>
</x-ui.modal>
