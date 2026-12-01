{{--
    Step 5, the MEAL manager: the plan exactly as the program manager entered
    it, every field read-only, the calendar, follow-up tasks, then approve or
    send it back with a reason.
--}}
<x-ui.panel data-plan-step="review">
<div class="flex flex-col gap-4 p-5">
    <div>
        <h2 class="text-lg font-bold">{{ __('annual_plans.wf.review_title') }}</h2>
        <p class="text-sm text-desk-ink-2">{!! __('annual_plans.wf.review_question', ['name' => e($plan->submitter?->name ?? '—'), 'plan' => e($plan->proposal->name), 'date' => e($formatMoment($plan->submitted_at))]) !!}</p>
    </div>
    <x-ui.alert tone="info">{{ __('annual_plans.wf.read_only_info') }}</x-ui.alert>

    <div class="flex flex-col gap-2.5" data-review-items>
        @foreach ($plan->items as $item)
            <div class="overflow-hidden rounded-lg border border-desk-line bg-paper" wire:key="ro-{{ $item->id }}">
                @include('tracking::pages.annual-plans._plan-item-head', ['item' => $item, 'isOpen' => true, 'readOnly' => true])
                @include('tracking::pages.annual-plans._plan-item-form', ['item' => $item, 'readOnly' => true])
            </div>
        @endforeach
    </div>

    <div class="flex flex-col gap-2"><h3 class="type-label text-desk-ink-3">{{ __('annual_plans.wf.whole_plan') }}</h3>@include('tracking::pages.annual-plans._plan-gantt')</div>

    <div class="flex flex-col gap-2" data-follow-ups>
        <h3 class="type-label text-desk-ink-3">{{ __('annual_plans.wf.follow_ups_title') }}</h3>
        <p class="text-sm text-desk-ink-2">{{ __('annual_plans.wf.follow_ups_help') }}</p>
        @foreach ($plan->followUps as $followUp)
            @php $followItem = $plan->items->firstWhere('id', $followUp->activity_plan_item_id); @endphp
            <div class="flex flex-wrap items-center gap-2 rounded-lg border border-desk-line bg-tint p-2.5" wire:key="fu-{{ $followUp->id }}" data-follow-up="{{ $followUp->id }}">
                <b class="min-w-0" dir="auto">{{ $followItem?->activity?->statement }}</b>
                <span class="text-sm text-desk-ink-2">{{ $followUp->trigger->label() }}</span>
                <span class="text-sm" dir="auto">→ {{ $followUp->description }}</span>
                <span class="min-w-0 flex-1"></span>
                <x-ui.button tone="ghost" size="sm" type="button" wire:click="confirmRemoveFollowUp({{ $followUp->id }})">{{ __('annual_plans.wf.remove') }}</x-ui.button>
            </div>
        @endforeach
        {{-- The three fields stay behind their own button, the way a missing activity is added on step 2. --}}
        @if ($addingFollowUp)
            <x-ui.section :title="__('annual_plans.wf.add_task')" :level="3" data-add-follow-up-form>
                <div class="flex flex-col gap-4">
                    <x-ui.form-select wire:model="followUpItem" :label="__('annual_plans.wf.activity')" data-test="follow-up-item">
                        <option value="">{{ __('annual_plans.wf.pick_activity') }}</option>
                        @foreach ($plan->items as $item)
                            <option value="{{ $item->id }}">{{ $item->activity?->statement }}</option>
                        @endforeach
                    </x-ui.form-select>
                    <x-ui.form-select wire:model="followUpTrigger" :label="__('annual_plans.wf.when')" data-test="follow-up-trigger">
                        @foreach ($this->followUpTriggers() as $trigger)
                            <option value="{{ $trigger->value }}">{{ $trigger->label() }}</option>
                        @endforeach
                    </x-ui.form-select>
                    <x-ui.form-input wire:model="followUpText" :label="__('annual_plans.wf.task_text')" maxlength="255" :placeholder="__('annual_plans.wf.follow_up_placeholder')" dir="auto" data-test="follow-up-text" autofocus />
                    <div class="flex flex-wrap items-center gap-2.5">
                        <x-ui.button tone="neutral" size="sm" type="button" wire:click="$set('addingFollowUp', false)">{{ __('annual_plans.wf.cancel') }}</x-ui.button>
                        <x-ui.button tone="primary" size="sm" type="button" wire:click="addFollowUp" wire:loading.attr="disabled" wire:target="addFollowUp" data-test="add-follow-up">{{ __('annual_plans.wf.add_task') }}</x-ui.button>
                    </div>
                </div>
            </x-ui.section>
        @else
            <div class="flex flex-wrap items-center gap-2.5">
                <x-ui.button tone="neutral" size="sm" type="button" wire:click="$set('addingFollowUp', true)" data-test="open-follow-up">+ {{ __('annual_plans.wf.add_task') }}</x-ui.button>
            </div>
        @endif
    </div>

    <x-ui.form-textarea wire:model="sendBackReason" :label="__('annual_plans.wf.send_back_title')" :placeholder="__('annual_plans.wf.send_back_placeholder')" dir="auto" data-test="send-back-reason" />
</div>
</x-ui.panel>

<div class="sticky bottom-0 z-5 flex flex-wrap items-center gap-2.5 rounded-panel border border-panel-border bg-paper p-3 shadow-card" data-plan-footer>
    <x-ui.button tone="neutral" size="sm" type="button" wire:click="sendBackPlan" data-test="send-back">↩︎ {{ __('annual_plans.wf.send_back_button') }}</x-ui.button>
    <span class="min-w-0 flex-1"></span>
    <x-ui.button tone="primary" size="sm" type="button" wire:click="$set('confirmingApproval', true)" data-test="approve-plan">{{ __('annual_plans.wf.approve_button') }} ✓</x-ui.button>
</div>

{{-- The app's own confirmation, never the browser's (user report 2026-11-12). --}}
{{-- The plan it falls on is named in the dialog: two plans can wait with MEAL at once. --}}
<x-ui.confirm-modal
    icon="check-badge"
    wire:model="confirmingApproval"
    tone="neutral"
    :title="__('annual_plans.wf.approve_button')"
    :message="__('annual_plans.wf.approve_confirm')"
    :record="$plan->proposal->name"
    :record-meta="$plan->program?->name"
    record-icon="calendar-date-range"
    confirm="approvePlan"
    :confirm-label="__('annual_plans.wf.approve_button')"
    confirm-test="confirm-approve-plan"
/>

<x-ui.confirm-modal
    wire:model="showRemoveFollowUpModal"
    close="cancelRemoveFollowUp"
    :title="__('annual_plans.wf.remove_follow_up_title')"
    :message="__('annual_plans.wf.remove_follow_up_message')"
    confirm="removeConfirmedFollowUp"
    :confirm-label="__('annual_plans.wf.remove')"
    confirm-test="confirm-remove-follow-up"
/>
