{{-- The related lists on ⚡show.blade.php, one at a time: subtasks (when there are some), files, and the activity history for whoever approves. --}}
@php
    $tabLabels = [
        'subtasks' => ['label' => __('tasks.subtasks'), 'count' => $this->subtasks->count(), 'test' => 'task-tab-subtasks'],
        'files' => ['label' => __('tasks.show.files'), 'count' => $this->attachments->count() ?: null, 'test' => 'task-tab-files'],
        'activity' => ['label' => __('tasks.show.activity'), 'count' => null, 'test' => 'task-activity-toggle'],
    ];
    $availableTabs = $this->availableTabs();
@endphp

@if (count($availableTabs) > 1)
    <x-ui.relation-tabs
        :tabs="array_map(fn (string $key): array => ['key' => $key, ...$tabLabels[$key]], $availableTabs)"
        :active="$tab"
    />
@endif

<div wire:loading.class="opacity-60" wire:target="tab" @if ($approvesTask) data-record-activity @endif>
    @if ($tab === 'subtasks' && in_array('subtasks', $availableTabs, true))
        @include('tracking::pages.tasks._show-subtasks')
    @elseif ($tab === 'activity' && $approvesTask)
        {{-- The history is for whoever approves the task (its creator, or an editor not doing the work); assignees see only the work. --}}
        <x-ui.panel :clip="false">
            <div id="task-activity-body" class="p-4" data-tab-panel="activity">
                <livewire:activity.timeline :subjects="['task' => [$this->task->id]]" :key="'task-activity-'.$this->task->id" />
            </div>
        </x-ui.panel>
    @else
        @include('tracking::pages.tasks._show-attachments')
    @endif
</div>
