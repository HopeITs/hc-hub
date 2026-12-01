{{-- The header on ⚡show.blade.php: breadcrumb, title, source line and the next-step / return buttons with the More menu. --}}
@use('Modules\Tracking\Enums\TaskStatus')
<x-ui.detail-header
    :back="\App\Support\BackUrl::for(route('tasks.index'))"
    id="task-detail-heading"
    :breadcrumbs="[
        ['label' => __('common.tasks'), 'url' => route('tasks.index')],
        ['label' => $this->task->title],
    ]"
    :title="$this->task->title"
    :unread="app(\App\Notifications\UnreadSubjects::class)->has(auth()->user(), 'task', $this->task->id)"
>
    <x-slot:meta>
        <span class="font-medium text-secondary-dark dark:text-ink">{{ $this->task->sourceLabel() }}</span>
        @if ($this->task->planMilestone?->plan !== null)
            <span aria-hidden="true">·</span>
            <a href="{{ route('activity-plans.show', $this->task->planMilestone->plan) }}" wire:navigate class="font-medium hover:underline" data-test="task-plan-milestone" dir="auto">
                {{ __('annual_plans.milestones.supports', ['name' => $this->task->planMilestone->title]) }}
            </a>
        @endif
        <span aria-hidden="true">·</span>
        <span>{{ __('tasks.created_by_name', ['name' => $this->task->creator->name]) }}</span>
        @if ($this->task->parentTask !== null)
            <span aria-hidden="true">·</span>
            <a href="{{ route('tasks.show', $this->task->parentTask) }}" wire:navigate class="font-medium hover:underline">
                {{ __('tasks.subtask_of_title', ['title' => $this->task->parentTask->title]) }}
            </a>
        @endif
        <x-tracking::tasks.paused-chip :task="$this->task" :paused-ids="$this->pausedProjectIds" :full="true" />
        @if ($this->task->isReportTask())
            <x-ui.enum-badge :case="$this->task->kind" data-test="report-task-chip" />
            @if ($this->task->reportUrl() !== null)
                <a href="{{ $this->task->reportUrl() }}" wire:navigate class="font-medium hover:underline">{{ __('tasks.open_report') }}</a>
            @endif
            <span class="basis-full text-xs text-secondary-medium dark:text-ink-muted" data-test="report-task-helper">{{ __('tasks.report_task_helper') }}</span>
        @endif
    </x-slot:meta>

    <x-slot:actions>
        <div class="flex items-center gap-2">
            @if ($nextStep !== null && $canUpdateTaskStatus)
                @if ($nextStep['to'] !== null)
                    @if ($this->task->status === TaskStatus::UnderReview && $approvesTask)
                        <x-ui.button tone="secondary" wire:click="startReturn" wire:loading.attr="disabled" wire:target="startReturn" data-test="task-return-button">{{ __('tasks.show.return') }}</x-ui.button>
                    @endif
                    <x-ui.button tone="primary" wire:click="changeStatus('{{ $nextStep['to']->value }}')" wire:loading.attr="disabled" wire:target="changeStatus" data-test="task-next-step">{{ $nextStep['label'] }}</x-ui.button>
                @else
                    <x-ui.button tone="secondary" disabled data-test="task-next-step">{{ $nextStep['label'] }}</x-ui.button>
                @endif
            @endif

            @if ($canEditTask || $canAddSubtask || $canMoveTask)
                <flux:dropdown align="end">
                    <flux:button variant="ghost" icon="ellipsis-horizontal" :aria-label="__('tasks.show.more_actions')" data-test="task-more-actions" />
                    <flux:menu>
                        @if ($canEditTask)
                            <flux:menu.item icon="pencil-square" x-on:click="$dispatch('task-edit-details')" data-test="task-edit-details-button">{{ $hasDescription ? __('tasks.show.edit_title_description') : __('tasks.show.add_description') }}</flux:menu.item>
                        @endif
                        @if ($canAddSubtask)
                            <flux:menu.item icon="plus" wire:click="openAddSubtaskModal" data-test="add-subtask-button">{{ __('tasks.add_subtask') }}</flux:menu.item>
                        @endif
                        @if ($canMoveTask)
                            <flux:menu.item icon="folder-arrow-down" wire:click="openMoveModal" data-test="task-move-button">{{ __('tasks.move_to') }}</flux:menu.item>
                        @endif
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
    </x-slot:actions>
</x-ui.detail-header>
