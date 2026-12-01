{{-- Section 2 of the plan: the logframe activities it runs, grouped by outcome. --}}
@php
    $groups = $this->activityGroups;
    $parentOptions = $this->activityParentOptions;
@endphp

<x-ui.panel data-plan-step="activities">
    <div class="flex flex-col gap-4 p-5">
        {{-- A standing link to the proposal's Logical Framework: activities are added and
             edited there, so the program manager always needs a way back to it, not only
             while the plan has no activities yet (the @empty branch below). --}}
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0 flex-1">
                <h2 class="text-lg font-bold">{{ __('annual_plans.wf.activities_title') }}</h2>
                <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.activities_question') }}</p>
            </div>
            <x-ui.button tone="neutral" size="sm" :href="route('proposals.show', [$plan->proposal, 'tab' => 'logframe'])" wire:navigate data-test="open-logframe-link">{{ __('annual_plans.wf.open_logframe') }}</x-ui.button>
        </div>

        @forelse ($groups as $group)
            <div class="flex flex-col gap-2" wire:key="outcome-{{ $loop->index }}">
                <h3 class="type-label text-desk-ink-3" dir="auto">{{ __('annual_plans.wf.outcome', ['name' => $group['outcome']]) }}</h3>
                @foreach ($group['activities'] as $activity)
                    <label class="flex cursor-pointer items-start gap-3.5 rounded-lg border border-desk-line-2 bg-paper px-4 py-3.5 has-checked:border-primary has-checked:bg-brand-soft" wire:key="pick-{{ $activity->id }}">
                        <input type="checkbox" class="mt-1 accent-primary" value="{{ $activity->id }}" wire:model.live="picked" data-test="pick-activity-{{ $activity->id }}">
                        <div><b dir="auto">{{ $activity->statement }}</b></div>
                    </label>
                @endforeach
            </div>
        @empty
            <x-ui.alert tone="warning" data-no-activities>
                {{ __('annual_plans.wf.no_activities') }}
                <x-slot:action>
                    <x-ui.button tone="neutral" size="sm" :href="route('proposals.show', [$plan->proposal, 'tab' => 'logframe'])" wire:navigate data-test="open-logframe">{{ __('annual_plans.wf.open_logframe') }}</x-ui.button>
                </x-slot:action>
            </x-ui.alert>
        @endforelse

        @if ($groups !== [])
            <div class="flex flex-wrap items-center gap-2.5">
                <x-ui.button tone="neutral" size="sm" type="button" wire:click="selectAllActivities" data-test="select-all-activities">{{ __('annual_plans.wf.select_all') }}</x-ui.button>
                <span class="min-w-0 flex-1 text-sm text-desk-ink-3">{{ trans_choice('annual_plans.wf.selected', count($picked), ['count' => count($picked)]) }}</span>
                @if ($picksUnsaved ?? false)
                    <span class="text-sm" data-picks-unsaved>{{ __('annual_plans.wf.activities_unsaved') }}</span>
                @endif
                <x-ui.button tone="primary" size="sm" type="button" wire:click="saveActivities" wire:loading.attr="disabled" wire:target="saveActivities" :disabled="$picked === [] || ! ($picksUnsaved ?? true)" data-test="save-activities">{{ __('annual_plans.wf.save_activities') }}</x-ui.button>
            </div>
        @endif
        @error('activities') <p class="text-xs font-bold text-status-critical">{{ $message }}</p> @enderror

        @if ($addingActivity)
            <x-ui.section :title="__('annual_plans.wf.add_activity')" :level="3" data-add-activity-form>
                <div class="flex flex-col gap-4">
                    <x-ui.form-input wire:model="newActivityName" :label="__('annual_plans.wf.activity_name')" maxlength="500" dir="auto" :placeholder="__('annual_plans.wf.activity_name_placeholder')" data-test="new-activity-name" autofocus />
                    <x-ui.form-select wire:model="newActivityParent" :label="__('annual_plans.wf.activity_serves')" data-test="new-activity-parent">
                        <option value="">{{ __('annual_plans.wf.pick_outcome') }}</option>
                        @foreach ($parentOptions as $option)
                            <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </x-ui.form-select>
                    {{-- The same two questions, words and buttons as the Logical Framework's "Add result". --}}
                    <x-ui.form-segmented
                        wire:model="newActivityKind"
                        :label="__('results_framework.activity_kind')"
                        :help="__('results_framework.activity_kind_help')"
                        required
                        :options="collect(\Modules\Tracking\Enums\ActivityKind::cases())->map(fn (\Modules\Tracking\Enums\ActivityKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()])->all()"
                    />
                    <x-ui.form-segmented
                        wire:model="newActivityPeriod"
                        :label="__('results_framework.checked')"
                        required
                        :options="collect(\Modules\Tracking\Enums\Period::cases())->map(fn (\Modules\Tracking\Enums\Period $period): array => ['value' => $period->value, 'label' => $period->label()])->all()"
                    />
                    <div class="flex flex-wrap items-center gap-2.5">
                        <x-ui.button tone="neutral" size="sm" type="button" wire:click="$set('addingActivity', false)">{{ __('annual_plans.wf.cancel') }}</x-ui.button>
                        <x-ui.button tone="primary" size="sm" type="button" wire:click="addActivity" wire:loading.attr="disabled" wire:target="addActivity" data-test="save-new-activity">{{ __('annual_plans.wf.add_activity') }}</x-ui.button>
                    </div>
                </div>
            </x-ui.section>
        @elseif ($parentOptions !== [])
            <div class="flex flex-wrap items-center gap-2.5">
                <x-ui.button tone="neutral" size="sm" type="button" wire:click="$set('addingActivity', true)" data-test="add-activity">+ {{ __('annual_plans.wf.add_activity') }}</x-ui.button>
                <span class="text-sm text-desk-ink-3">{{ __('annual_plans.wf.missing_activity') }}</span>
            </div>
        @endif
    </div>
</x-ui.panel>
