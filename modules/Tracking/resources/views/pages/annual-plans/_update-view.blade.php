{{--
    A monthly update read by everyone involved, at every stage (2026-11-11):
    the review chain, the whole content of both parts read only, the MEAL
    officer's Accountability & Feedback, the program manager's note and the
    questions, then the decision of whoever holds it now.
--}}
@use('Modules\Tracking\Enums\PlanUpdateStatus')

@php
    $chainStage = match ($status) {
        PlanUpdateStatus::Sent => 0,
        PlanUpdateStatus::OfficerApproved => 1,
        PlanUpdateStatus::Reviewed => 2,
        PlanUpdateStatus::Seen => 3,
        default => -1,
    };
    $officerName = \Modules\Hr\Models\Employee::query()->whereKey(\Modules\Tracking\Support\MealCoverage::responsibleForLocation($location))->get()->pluck('name')->implode(', ') ?: null;
    $chain = [
        [__('annual_plans.up.role_project_manager'), $record?->sender?->name ?? \Modules\Hr\Models\Employee::query()->whereKey($location->responsible_employee_id)->first()?->name, __('annual_plans.up.chain_fills'), $record?->sent_at],
        [__('annual_plans.up.role_officer'), $record?->officer?->name ?? $officerName, __('annual_plans.up.chain_officer'), $record?->officer_approved_at],
        [__('annual_plans.up.role_meal_manager'), $record?->reviewer?->name ?? \Modules\Hr\Models\Employee::query()->whereKey(\Modules\Tracking\Support\MealCoverage::mealManagerEmployeeId())->first()?->name, __('annual_plans.up.chain_meal'), $record?->reviewed_at],
        [__('annual_plans.up.role_program_manager'), $record?->seer?->name ?? $plan->program?->manager?->name, __('annual_plans.up.chain_pm'), $record?->seen_at],
    ];
    $doneWords = [__('annual_plans.up.done_sent'), __('annual_plans.up.done_approved'), __('annual_plans.up.done_reviewed'), __('annual_plans.up.done_seen')];
@endphp

@if ($record === null || $status === PlanUpdateStatus::Draft)
    <x-ui.empty-state icon="clock" :heading="__('annual_plans.up.not_sent_title')" :body="__('annual_plans.up.not_sent_body', ['date' => $formatMoment($this->dueDate())])" data-update-not-sent />
@else
    <ol class="grid grid-cols-2 gap-2 md:grid-cols-4" data-chain>
        @foreach ($chain as $index => [$role, $name, $todo, $at])
            @php
                // Steps 3 and 4 (MEAL manager, program manager) run at the same time once the officer approves.
                $isDone = $index < 2 ? $index <= $chainStage : $at !== null && $status !== PlanUpdateStatus::Returned && $chainStage >= 1;
                $isNow = $status !== PlanUpdateStatus::Returned && ! $isDone && ($index < 2 ? $index === $chainStage + 1 : $chainStage >= 1);
            @endphp
            <li @class(['flex min-w-0 flex-col gap-0.5 rounded-lg border p-2.5 text-xs text-desk-ink-2', 'border-transparent bg-status-good-soft' => $isDone, 'border-primary bg-paper ring-1 ring-primary' => $isNow, 'border-desk-line bg-paper' => ! $isDone && ! $isNow]) @if ($isNow) aria-current="step" @endif data-chain-state="{{ $isDone ? 'done' : ($isNow ? 'now' : 'todo') }}">
                <span class="type-label text-desk-ink-3">{{ $index + 1 }} · {{ $role }}</span>
                <b class="text-sm text-desk-ink" dir="auto">{{ $name ?? '—' }}</b>
                <span>{{ $isDone ? '✓ '.$doneWords[$index].($at ? ' · '.$at->translatedFormat('j M') : '') : ($isNow ? __('annual_plans.up.now').' · '.$todo : $todo) }}</span>
            </li>
        @endforeach
    </ol>

    @if ($status === PlanUpdateStatus::Returned)
        <x-ui.alert tone="danger"><b>{{ __('annual_plans.up.returned_to_pm_by', ['name' => $record->returner?->name ?? '—']) }}</b> “<span dir="auto">{{ $record->return_reason }}</span>”</x-ui.alert>
    @elseif ($status === PlanUpdateStatus::Sent && $record->returned_to === 'officer')
        <x-ui.alert tone="warning"><b>{{ __('annual_plans.up.returned_to_officer_by', ['name' => $record->returner?->name ?? '—']) }}</b> “<span dir="auto">{{ $record->return_reason }}</span>”</x-ui.alert>
    @endif
    @if ($record->resent)<p class="text-xs text-desk-ink-3">{{ __('annual_plans.up.sent_again_note') }}</p>@endif

    <x-ui.panel data-update-read>
        <div class="flex flex-col gap-4 p-5">
            <div class="type-label border-t border-desk-line pt-3.5 text-brand-ink">{{ __('annual_plans.up.part1') }}</div>
            @include('tracking::pages.annual-plans._update-weeks', ['readOnly' => true])
            @include('tracking::pages.annual-plans._update-numbers', ['readOnly' => true])
            <div class="type-label border-t border-desk-line pt-3.5 text-brand-ink">{{ __('annual_plans.up.part2') }}</div>
            <div class="flex flex-col gap-2">
                <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_done') }}</span>
                <p class="whitespace-pre-line text-sm" dir="auto">{{ $record->activities_implemented }}</p>
            </div>
            @include('tracking::pages.annual-plans._update-beneficiaries', ['readOnly' => true, 'total' => (int) $record->males + (int) $record->females])
            <div class="flex flex-col gap-2"><span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_challenges') }}</span><p class="whitespace-pre-line text-sm" dir="auto">{{ $record->challenges }}</p></div>
            <div class="flex flex-col gap-2"><span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_next') }}</span><p class="whitespace-pre-line text-sm" dir="auto">{{ $record->next_month }}</p></div>
            <div class="flex flex-col gap-2" data-accountability>
                @if ($mode === 'officer')
                    <x-ui.form-textarea wire:model="accountability" :label="__('annual_plans.up.section_accountability')" :help="__('annual_plans.up.role_officer')" :placeholder="__('annual_plans.up.accountability_placeholder')" dir="auto" data-test="accountability" />
                @else
                    <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.section_accountability') }} <span class="text-xs font-normal text-desk-ink-3">({{ __('annual_plans.up.role_officer') }})</span></span>
                    <p class="whitespace-pre-line text-sm" dir="auto">{{ $record->accountability ?: __('annual_plans.up.not_written') }}</p>
                @endif
            </div>
            @if ($record->program_manager_note)
                <div class="flex flex-col gap-2" data-pm-note><span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.pm_note_title', ['name' => $record->seer?->name ?? '—']) }}</span><p class="text-sm" dir="auto">{{ $record->program_manager_note }}</p></div>
            @endif
            @if ($record->questions->isNotEmpty())
                <div class="flex flex-col gap-2" data-questions>
                    <span class="text-sm font-bold text-desk-ink-2">{{ __('annual_plans.up.questions_title') }}</span>
                    @foreach ($record->questions as $q)
                        <p class="text-sm"><b>{{ $q->user?->name }}</b> <span class="text-xs text-desk-ink-3">{{ $q->created_at?->translatedFormat('j M') }}</span>: <span dir="auto">{{ $q->body }}</span></p>
                    @endforeach
                </div>
            @endif
            <div class="flex flex-wrap items-center gap-2.5">
                <x-ui.button tone="neutral" size="sm" :href="route('plan-updates.export', [$plan, $location, $this->month, 'format' => 'pdf'])" target="_blank" rel="noopener">{{ __('annual_plans.up.export_pdf') }}</x-ui.button>
                <x-ui.button tone="neutral" size="sm" :href="route('plan-updates.export', [$plan, $location, $this->month, 'format' => 'xlsx'])">{{ __('annual_plans.up.export_excel') }}</x-ui.button>
            </div>
        </div>
    </x-ui.panel>

    @if ($mode === 'officer')
        <x-ui.panel data-decision="officer">
            <div class="flex flex-col gap-4 p-5">
                <div>
                    <h2 class="text-lg font-bold">{{ __('annual_plans.up.your_decision') }}</h2>
                    <p class="text-xs text-desk-ink-3">{{ __('annual_plans.up.officer_deadline', ['date' => $formatMoment(($record->sent_at ?? now())->addDays(3))]) }}</p>
                </div>
                <x-ui.form-textarea wire:model="reason" :label="__('annual_plans.up.col_reason')" :placeholder="__('annual_plans.up.reason_placeholder')" dir="auto" data-test="reason" />
                <div class="flex flex-wrap items-center gap-2.5">
                    <x-ui.button tone="primary" size="sm" type="button" wire:click="officerApprove" wire:loading.attr="disabled" wire:target="officerApprove" data-test="officer-approve">{{ __('annual_plans.up.approve') }} ✓</x-ui.button>
                    <x-ui.button tone="neutral" size="sm" type="button" wire:click="officerReturn" data-test="officer-return">{{ __('annual_plans.up.return_to_pm') }}</x-ui.button>
                    <x-ui.button tone="neutral" size="sm" type="button" x-on:click="$wire.question = $wire.reason; $wire.askQuestion()" data-test="officer-ask">{{ __('annual_plans.up.ask') }}</x-ui.button>
                </div>
            </div>
        </x-ui.panel>
    @elseif ($mode === 'meal')
        <x-ui.panel data-decision="meal">
            <div class="flex flex-col gap-4 p-5">
                <div>
                    <h2 class="text-lg font-bold">{{ __('annual_plans.up.your_review') }}</h2>
                    <p class="text-xs text-desk-ink-3">{{ __('annual_plans.up.meal_deadline', ['date' => $formatMoment(($record->officer_approved_at ?? now())->addDays(3))]) }}</p>
                </div>
                <x-ui.form-textarea wire:model="reason" :label="__('annual_plans.up.col_reason')" :placeholder="__('annual_plans.up.reason_placeholder')" dir="auto" data-test="reason" />
                <div class="flex flex-wrap items-center gap-2.5 text-sm" role="radiogroup" aria-label="{{ __('annual_plans.up.return_to') }}">
                    <b>{{ __('annual_plans.up.return_to') }}</b>
                    <label class="inline-flex items-center gap-1.5"><input type="radio" class="accent-primary" wire:model="returnTo" value="project_manager"> {{ __('annual_plans.up.role_project_manager') }}</label>
                    <label class="inline-flex items-center gap-1.5"><input type="radio" class="accent-primary" wire:model="returnTo" value="officer"> {{ __('annual_plans.up.role_officer') }}</label>
                </div>
                <div class="flex flex-wrap items-center gap-2.5">
                    <x-ui.button tone="primary" size="sm" type="button" wire:click="mealReviewed" wire:loading.attr="disabled" wire:target="mealReviewed" data-test="meal-reviewed">{{ __('annual_plans.up.mark_reviewed') }} ✓</x-ui.button>
                    <x-ui.button tone="neutral" size="sm" type="button" wire:click="mealReturn" data-test="meal-return">{{ __('annual_plans.up.return') }}</x-ui.button>
                    <x-ui.button tone="neutral" size="sm" type="button" x-on:click="$wire.question = $wire.reason; $wire.askQuestion()" data-test="meal-ask">{{ __('annual_plans.up.ask') }}</x-ui.button>
                </div>
            </div>
        </x-ui.panel>
    @elseif ($mode === 'program')
        <x-ui.panel data-decision="program">
            <div class="flex flex-col gap-4 p-5">
                <h2 class="text-lg font-bold">{{ __('annual_plans.up.mark_seen_title') }}</h2>
                <x-ui.form-textarea wire:model="pmNote" :label="__('annual_plans.up.pm_note_heading')" :placeholder="__('annual_plans.up.pm_note_placeholder')" dir="auto" data-test="pm-note" />
                <div class="flex flex-wrap items-center gap-2.5"><x-ui.button tone="primary" size="sm" type="button" wire:click="markSeen" wire:loading.attr="disabled" wire:target="markSeen" data-test="mark-seen">{{ __('annual_plans.up.mark_seen') }} ✓</x-ui.button></div>
            </div>
        </x-ui.panel>
    @elseif ($mode === 'answer')
        <x-ui.panel data-decision="answer">
            <div class="flex flex-col gap-4 p-5">
                <x-ui.form-textarea wire:model="answer" :label="__('annual_plans.up.answer_title')" dir="auto" data-test="answer" />
                <div class="flex flex-wrap items-center gap-2.5"><x-ui.button tone="primary" size="sm" type="button" wire:click="sendAnswer" wire:loading.attr="disabled" wire:target="sendAnswer" data-test="send-answer">{{ __('annual_plans.up.send_answer') }}</x-ui.button></div>
            </div>
        </x-ui.panel>
    @endif
@endif
