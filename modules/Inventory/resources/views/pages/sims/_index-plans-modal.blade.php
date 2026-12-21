{{--
    The plan catalogue modal of the SIM register. Included by
    ⚡index.blade.php; reads $this->plans, $planForm and $editingPlanId.
    Plans are listed by operator; the form below adds or edits one. A plan is
    retired with the toggle, never deleted.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

<x-ui.modal wire:model="showPlansModal" size="lg" :title="__('inventory.sims.plans_modal.title')" :description="__('inventory.sims.plans_modal.description')" close="closePlans">
    @if ($showPlansModal)
        <div class="grid gap-y-4" data-test="plans-panel">
            @if ($this->plans->isEmpty())
                <p class="text-sm {{ $muted }}">{{ __('inventory.sims.plans_modal.empty') }}</p>
            @else
                @foreach ($this->plans->groupBy('operator') as $operatorKey => $operatorPlans)
                    <div wire:key="plans-{{ $operatorKey }}">
                        <h3 class="type-label mb-1">{{ __('inventory.sims.operators.'.$operatorKey) }}</h3>
                        <ul class="divide-y divide-panel-border">
                            @foreach ($operatorPlans as $plan)
                                <li class="flex items-center justify-between gap-3 py-2" wire:key="plan-{{ $plan->id }}" data-plan="{{ $plan->id }}">
                                    <div class="min-w-0">
                                        <span class="flex flex-wrap items-center gap-2">
                                            <span class="font-semibold" dir="auto">{{ $plan->name }}</span>
                                            @if ($plan->is_active)
                                                <x-ui.tone-badge tone="active">{{ __('inventory.sims.plans_modal.active') }}</x-ui.tone-badge>
                                            @else
                                                <x-ui.tone-badge tone="neutral">{{ __('inventory.sims.plans_modal.retired') }}</x-ui.tone-badge>
                                            @endif
                                        </span>
                                        <span class="block text-xs {{ $muted }}" dir="auto">
                                            {{ collect([$plan->price !== null ? number_format((float) $plan->price, 2) : null, $plan->data, $plan->sms, $plan->minutes])->filter()->implode(' · ') }}
                                            {{ trans_choice('inventory.sims.plans_modal.lines', $plan->lines_count, ['count' => $plan->lines_count]) }}
                                        </span>
                                    </div>
                                    <div class="flex shrink-0 gap-1">
                                        <x-button variant="ghost" size="sm" icon="pencil-square" wire:click="editPlan({{ $plan->id }})" :aria-label="__('inventory.sims.plans_modal.edit', ['name' => $plan->name])" data-test="edit-plan" />
                                        <x-button variant="ghost" size="sm" :icon="$plan->is_active ? 'archive-box' : 'arrow-uturn-left'" wire:click="togglePlan({{ $plan->id }})" :aria-label="__($plan->is_active ? 'inventory.sims.plans_modal.retire' : 'inventory.sims.plans_modal.activate', ['name' => $plan->name])" data-test="toggle-plan" />
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            @endif

            <form wire:submit="savePlan" class="grid gap-x-4 gap-y-3 border-t border-panel-border pt-4 @2xl/modal:grid-cols-2" data-test="plan-form">
                <h3 class="type-label @2xl/modal:col-span-2">{{ $editingPlanId === null ? __('inventory.sims.plans_modal.add_title') : __('inventory.sims.plans_modal.edit_title') }}</h3>

                <x-ui.form-segmented
                    wire:model="planForm.operator"
                    :label="__('inventory.sims.plans_modal.fields.operator')"
                    required
                    :options="array_map(fn (string $operatorKey): array => ['value' => $operatorKey, 'label' => __('inventory.sims.operators.'.$operatorKey)], \Modules\Inventory\Models\SimLine::OPERATORS)"
                />
                <x-ui.form-input wire:model="planForm.name" :label="__('inventory.sims.plans_modal.fields.name')" maxlength="100" required dir="auto" />
                <x-ui.form-input wire:model="planForm.price" :label="__('inventory.sims.plans_modal.fields.price')" type="number" step="0.01" min="0" dir="ltr" />
                <x-ui.form-input wire:model="planForm.data" :label="__('inventory.sims.plans_modal.fields.data')" maxlength="30" dir="auto" />
                <x-ui.form-input wire:model="planForm.sms" :label="__('inventory.sims.plans_modal.fields.sms')" maxlength="30" dir="auto" />
                <x-ui.form-input wire:model="planForm.minutes" :label="__('inventory.sims.plans_modal.fields.minutes')" maxlength="30" dir="auto" />
                <flux:checkbox wire:model="planForm.is_active" :label="__('inventory.sims.plans_modal.fields.is_active')" class="@2xl/modal:col-span-2" />

                <div class="flex flex-wrap justify-between gap-2 @2xl/modal:col-span-2">
                    <x-button type="submit" variant="primary" size="sm" icon="check" data-test="save-plan">{{ __('inventory.sims.plans_modal.save') }}</x-button>
                    @if ($editingPlanId !== null)
                        <x-button variant="ghost" size="sm" icon="plus" wire:click="newPlan" data-test="new-plan">{{ __('inventory.sims.plans_modal.new') }}</x-button>
                    @endif
                </div>
            </form>
        </div>
    @endif
</x-ui.modal>
