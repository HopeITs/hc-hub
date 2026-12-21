<?php

use App\Actions\Desk\SendNudge;
use Modules\Tracking\Enums\TaskPriority;
use Modules\Tracking\Enums\TaskStatus;
use App\Livewire\Concerns\PreviewsFiles;
use Modules\Tracking\Livewire\Concerns\Tasks\ManagesSubtasks;
use Modules\Tracking\Livewire\Concerns\Tasks\ManagesTaskAttachments;
use Modules\Tracking\Livewire\Concerns\Tasks\ManagesTaskDelivery;
use Modules\Tracking\Livewire\Concerns\Tasks\MovesTask;
use Modules\Hr\Models\Employee;
use Modules\Core\Models\Program;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Models\TaskAttachment;
use Modules\Tracking\Support\TaskWorkflow;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Tracking\Models\ProposalLocation;

new #[Layout('layouts::desk'), Title('titles.task')] class extends Component
{
    use ManagesSubtasks {
        addSubtask as protected storeSubtask;
    }
    use ManagesTaskAttachments;
    use ManagesTaskDelivery;
    use MovesTask;
    use PreviewsFiles;
    use WithFileUploads;

    #[Locked]
    public int $taskId;

    public string $title = '';

    public string $description = '';

    public string $taskStatus = 'todo';

    public string $taskPriority = 'medium';

    public string $startDate = '';

    public string $dueDate = '';

    public string $completedDate = '';

    public string $progressPercentage = '0';

    /** @var array<int, string> */
    public array $assignedTo = [];

    public bool $evidenceRequired = false;

    /**
     * The centers (proposal rows) whose HR center is deactivated, read once so the
     * «Paused» chip costs no query per row (D-66, W-02).
     *
     * @return list<int>
     */
    #[Computed]
    public function pausedCenterIds(): array
    {
        return ProposalLocation::pausedIds();
    }

    /**
     * The open related list: files, subtasks or activity. Activity is only
     * built once its tab is open, so the timeline costs nothing otherwise.
     */
    public string $tab = 'files';

    public ?int $removingAssigneeId = null;

    public bool $showRemoveAssigneeModal = false;

    /**
     * What to fix, when the approver sends an Under review task back.
     */
    public string $reviewNote = '';

    /**
     * The related lists this person can open on the task.
     *
     * @return list<string>
     */
    public function availableTabs(): array
    {
        return array_values(array_filter([
            $this->task->parent_task_id === null && $this->subtasks->isNotEmpty() ? 'subtasks' : null,
            'files',
            TaskWorkflow::approves(auth()->user(), $this->task) ? 'activity' : null,
        ]));
    }

    /**
     * Add the subtask, then show the subtasks list it joined.
     */
    public function addSubtask(): void
    {
        $this->storeSubtask();
        $this->tab = 'subtasks';
    }

    public function updatedTab(): void
    {
        if (! in_array($this->tab, $this->availableTabs(), true)) {
            $this->tab = $this->availableTabs()[0];
        }
    }

    public function mount(Task $task): void
    {
        Gate::authorize('view', $task);

        $this->taskId = $task->id;

        $freshTask = $this->task;
        $this->title = $freshTask->title;
        $this->description = $freshTask->description ?? '';
        $this->taskStatus = $freshTask->status->value;
        $this->taskPriority = $freshTask->priority->value;
        $this->startDate = $freshTask->start_date?->toDateString() ?? '';
        $this->dueDate = $freshTask->due_date?->toDateString() ?? '';
        $this->completedDate = $freshTask->completed_date?->toDateString() ?? '';
        $this->progressPercentage = (string) $freshTask->progress_percentage;
        $this->evidenceRequired = $freshTask->evidence_required;
        $this->tab = $this->availableTabs()[0];
        $this->assignedTo = $freshTask->taskAssignees->pluck('employee_id')->map(fn (int $id): string => (string) $id)->all();
    }

    #[Computed]
    public function task(): Task
    {
        return Task::query()
            ->select([
                'id',
                'parent_task_id',
                'source_type',
                'source_id',
                'title',
                'description',
                'status',
                'priority',
                'start_date',
                'due_date',
                'completed_date',
                'progress_percentage',
                'evidence_required',
                'returned_reason',
                'created_by',
                'kind',
                'department_id',
                'delivery_state',
                'media_kinds',
                'reportable_type',
                'reportable_id',
                'activity_plan_milestone_id',
            ])
            ->with([
                'source' => fn (MorphTo $source) => $source
                    ->morphWith([
                        Proposal::class => ['donor:id,name', 'locations:id,proposal_id,city_id,city_wide,program_id'],
                        // Y-16 (D-93): a task's center, with what the header names and the
                        // proposal dates its period falls back to.
                        ProposalLocation::class => ['program', 'responsible', 'city', 'centers', 'proposal:id,slug,name,donor_id,planned_date_begin,planned_date_end,actual_date_begin,actual_date_end,extended_date_end', 'proposal.donor:id,name'],
                        Program::class => ['manager', 'strategy:id,name'],
                    ])
                    ->morphWithCount([Program::class => ['locations']]),
                'planMilestone:id,activity_plan_id,title',
                'planMilestone.plan:id,slug',
                'taskAssignees.employee:id,first_name_en,last_name_en,first_name_ar,last_name_ar',
                'creator:id,email',
                'parentTask:id,title',
            ])
            ->findOrFail($this->taskId);
    }

    /**
     * Save the task. Editors (tasks.update, or the task's creator) change
     * every field; its assignees may only move status and progress, so for
     * them every other field keeps its stored value. Moving an unstarted
     * task to In progress sets its start date to today.
     */
    public function updateTask(): void
    {
        $task = Task::query()->findOrFail($this->taskId);
        $canEdit = Gate::allows('update', $task);

        if (! $canEdit) {
            Gate::authorize('updateStatus', $task);
        }

        $this->title = trim($this->title);
        $this->description = trim($this->description);

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'taskStatus' => ['required', new Enum(TaskStatus::class)],
            'taskPriority' => ['required', new Enum(TaskPriority::class)],
            'startDate' => ['nullable', 'date'],
            'dueDate' => ['nullable', 'date', Rule::when($this->startDate !== '', ['after_or_equal:startDate'])],
            'completedDate' => ['nullable', 'date'],
            'progressPercentage' => ['required', 'integer', 'min:0', 'max:100'],
            'assignedTo' => ['array'],
            'assignedTo.*' => ['integer', Rule::exists(Employee::class, 'id')],
        ], [
            'title.required' => __('tasks.enter_a_task_title'),
            'assignedTo.*.exists' => __('tasks.the_selected_assignee_is_no_longer_available'),
            'dueDate.after_or_equal' => __('tasks.the_due_date_cannot_fall_before_the_start_date'),
            'progressPercentage.min' => __('tasks.progress_cannot_be_negative'),
            'progressPercentage.max' => __('tasks.progress_cannot_exceed_100_percent'),
        ]);

        $dueDateKept = $canEdit && $task->created_by !== auth()->id() && $validated['dueDate'] !== ($task->due_date?->toDateString() ?? '');

        if ($dueDateKept) {
            $validated['dueDate'] = $task->due_date?->toDateString() ?? '';
            $this->dueDate = $validated['dueDate'];
        }

        $evidenceKept = $canEdit && $task->created_by !== auth()->id() && $this->evidenceRequired !== $task->evidence_required;

        if ($evidenceKept) {
            $this->evidenceRequired = $task->evidence_required;
        }

        $from = $task->status;
        $approved = TaskWorkflow::approves(auth()->user(), $task);
        $note = SendNudge::cleanNote($this->reviewNote);
        TaskWorkflow::guard(auth()->user(), $task, TaskStatus::from($validated['taskStatus']), $note, 'taskStatus');

        $startsWork = $validated['taskStatus'] === TaskStatus::InProgress->value
            && $from !== TaskStatus::InProgress
            && $task->start_date === null
            && $validated['startDate'] === '';

        if ($startsWork) {
            $validated['startDate'] = today()->toDateString();
            $this->startDate = $validated['startDate'];
        }

        $returnsWork = $from === TaskStatus::UnderReview
            && in_array($validated['taskStatus'], [TaskStatus::Todo->value, TaskStatus::InProgress->value], true)
            && $note !== null && $note !== '';

        DB::transaction(function () use ($task, $validated, $canEdit, $startsWork, $returnsWork, $note): void {
            $progress = [
                ...($startsWork ? ['start_date' => $validated['startDate']] : []),
                ...($returnsWork ? ['returned_reason' => $note] : []),
                ...($validated['taskStatus'] === TaskStatus::Done->value ? ['returned_reason' => null] : []),
                'status' => $validated['taskStatus'],
                'completed_date' => $validated['completedDate'] === '' ? null : $validated['completedDate'],
                'progress_percentage' => (int) $validated['progressPercentage'],
            ];

            if (! $canEdit) {
                $task->fill($progress)->save();

                return;
            }

            $task->fill([
                ...$progress,
                'title' => $validated['title'],
                'description' => $validated['description'] === '' ? null : $validated['description'],
                'priority' => $validated['taskPriority'],
                'start_date' => $validated['startDate'] === '' ? null : $validated['startDate'],
                'due_date' => $validated['dueDate'] === '' ? null : $validated['dueDate'],
                'evidence_required' => $this->evidenceRequired,
            ])->save();

            $employeeIds = collect($validated['assignedTo'])->map(fn ($id): int => (int) $id)->unique()->values();

            $task->taskAssignees()->whereNotIn('employee_id', $employeeIds)->delete();
            $existingIds = $task->taskAssignees()->pluck('employee_id');

            $employeeIds->diff($existingIds)->each(fn (int $employeeId) => $task->taskAssignees()->create([
                'employee_id' => $employeeId,
            ]));
        });

        TaskWorkflow::announce(auth()->user(), $task, $from, $approved, $note);
        $this->reviewNote = '';
        unset($this->task);

        if ($dueDateKept) {
            Flux::toast(variant: 'danger', text: __('tasks.only_the_task_creator_can_change_the_due_date'));
        }

        if ($evidenceKept) {
            Flux::toast(variant: 'danger', text: __('tasks.only_the_task_creator_can_change_proof'));
        }

        Flux::toast(variant: 'success', text: __('tasks.task_updated'));
    }

    /**
     * The properties column saves each field the moment it changes. A
     * refused change puts the field back to its stored value and shows why.
     */
    public function updated(string $property): void
    {
        $field = Str::before($property, '.');

        if (in_array($field, ['taskPriority', 'startDate', 'dueDate', 'completedDate', 'progressPercentage', 'assignedTo', 'evidenceRequired'], true)) {
            $this->saveInPlace($field);
        }
    }

    /**
     * Move the task to another status from the properties column. An
     * approver sending an Under review task back first writes a note, so
     * that move waits for sendBack().
     */
    public function changeStatus(string $status): void
    {
        if (TaskStatus::tryFrom($status) === null) {
            return;
        }

        $this->taskStatus = $status;

        if ($this->reviewNoteNeeded()) {
            return;
        }

        $this->saveInPlace('taskStatus');
    }

    /**
     * Open the Return box: the approver sends an Under review task back to
     * To do, and sendBack() saves it once the reason is written.
     */
    public function startReturn(): void
    {
        if ($this->task->status !== TaskStatus::UnderReview || ! TaskWorkflow::approves(auth()->user(), $this->task)) {
            return;
        }

        $this->resetValidation(['taskStatus', 'reviewNote']);
        $this->taskStatus = TaskStatus::Todo->value;
    }

    /**
     * Send an Under review task back with the approver's note.
     */
    public function sendBack(): void
    {
        $this->updateTask();
    }

    /**
     * Drop a status move that is waiting for its send-back note.
     */
    public function cancelStatusChange(): void
    {
        $this->reviewNote = '';
        $this->resetValidation(['taskStatus', 'reviewNote']);
        $this->restoreProperty('taskStatus');
    }

    /**
     * Whether the chosen status sends an Under review task back, which
     * TaskWorkflow lets the approver do only with a note.
     */
    public function reviewNoteNeeded(): bool
    {
        return $this->task->status === TaskStatus::UnderReview
            && in_array($this->taskStatus, [TaskStatus::Todo->value, TaskStatus::InProgress->value], true)
            && TaskWorkflow::approves(auth()->user(), $this->task);
    }

    /**
     * Save the title and description edited in place.
     */
    public function saveDetails(): void
    {
        $this->updateTask();
        $this->dispatch('task-details-saved');
    }

    /**
     * Take one person off the task from their chip's x, saved at once like
     * every other details field (editors only; updateTask keeps the
     * assignees for everyone else).
     */
    public function removeAssignee(int $employeeId): void
    {
        $this->assignedTo = array_values(array_filter(
            $this->assignedTo,
            fn (string $assignedId): bool => (int) $assignedId !== $employeeId,
        ));

        $this->saveInPlace('assignedTo');
    }

    public function confirmRemoveAssignee(int $id): void
    {
        $this->removingAssigneeId = $id;
        $this->showRemoveAssigneeModal = true;
    }

    public function cancelRemoveAssignee(): void
    {
        $this->removingAssigneeId = null;
        $this->showRemoveAssigneeModal = false;
    }

    /**
     * The confirmed removal: runs only on the dialog's own button.
     */
    public function removeConfirmedAssignee(): void
    {
        $id = $this->removingAssigneeId;
        $this->cancelRemoveAssignee();

        if ($id !== null) {
            $this->removeAssignee($id);
        }
    }

    /**
     * Throw away an unsaved title or description edit.
     */
    public function cancelDetails(): void
    {
        $this->resetValidation(['title', 'description']);
        $this->restoreProperty('title');
        $this->restoreProperty('description');
    }

    /**
     * Save after one property changed; on refusal put it back and rethrow
     * so the error shows beside the field.
     */
    protected function saveInPlace(string $field): void
    {
        try {
            $this->updateTask();
        } catch (ValidationException $exception) {
            $this->restoreProperty($field);

            throw $exception;
        }
    }

    /**
     * Reset one form property to the value stored on the task.
     */
    protected function restoreProperty(string $field): void
    {
        unset($this->task);
        $storedTask = $this->task;

        match ($field) {
            'title' => $this->title = $storedTask->title,
            'description' => $this->description = $storedTask->description ?? '',
            'taskStatus' => $this->taskStatus = $storedTask->status->value,
            'taskPriority' => $this->taskPriority = $storedTask->priority->value,
            'startDate' => $this->startDate = $storedTask->start_date?->toDateString() ?? '',
            'dueDate' => $this->dueDate = $storedTask->due_date?->toDateString() ?? '',
            'completedDate' => $this->completedDate = $storedTask->completed_date?->toDateString() ?? '',
            'progressPercentage' => $this->progressPercentage = (string) $storedTask->progress_percentage,
            'assignedTo' => $this->assignedTo = $storedTask->taskAssignees->pluck('employee_id')->map(fn (int $id): string => (string) $id)->all(),
            'evidenceRequired' => $this->evidenceRequired = $storedTask->evidence_required,
            default => null,
        };
    }

    /**
     * The task's attachments, in the order the page lists them.
     *
     * @return Collection<int, TaskAttachment>
     */
    protected function previewableFiles(): Collection
    {
        return $this->attachments;
    }

    /**
     * Viewing is not an edit, so it stays available to anyone who can see
     * the task. An id that is not one of this task's attachments is a 404.
     */
    protected function previewableFileId(int $fileId): ?int
    {
        return $this->taskAttachment($fileId)->id;
    }
};
?>

<section class="@container/detail flex w-full flex-1 flex-col gap-4 text-secondary-dark dark:text-ink" aria-labelledby="task-detail-heading">
    @php
        $canEditTask = auth()->user()->can('update', $this->task);
        $canUpdateTaskStatus = $canEditTask || auth()->user()->can('updateStatus', $this->task);
        $canRescheduleTask = $canEditTask && $this->task->created_by === auth()->id();
        $canEditAttachments = auth()->user()->can('manageFiles', $this->task);
        $approvesTask = \Modules\Tracking\Support\TaskWorkflow::approves(auth()->user(), $this->task);
        $hasDescription = filled($this->task->description);
        $canAddSubtask = $this->task->parent_task_id === null && auth()->user()->can('create', \Modules\Tracking\Models\Task::class);
        $canMoveTask = $this->moveDestinations !== null && $canEditTask;
        $nextStep = match ($this->task->status) {
            TaskStatus::Todo => ['label' => __('tasks.show.start_task'), 'to' => TaskStatus::InProgress],
            TaskStatus::InProgress => $approvesTask
                ? ['label' => __('tasks.show.mark_done'), 'to' => TaskStatus::Done]
                : ['label' => __('tasks.show.submit_for_review'), 'to' => TaskStatus::UnderReview],
            TaskStatus::UnderReview => $approvesTask
                ? ['label' => __('tasks.show.approve_done'), 'to' => TaskStatus::Done]
                : ['label' => __('tasks.show.waiting_for_approval'), 'to' => null],
            TaskStatus::Done => null,
        };
    @endphp

    @include('tracking::pages.tasks._show-header')

    @include('tracking::pages.tasks._show-status-panel')

    @include('tracking::pages.tasks._show-delivery')

    @if (filled($this->task->returned_reason) && $this->task->status !== TaskStatus::Done && $this->task->delivery_state !== \Modules\Tracking\Enums\DeliveryState::Returned)
        <div class="flex items-start gap-3 rounded-panel border border-line-strong bg-white p-3 dark:bg-surface-1" role="note" data-test="task-returned-reason">
            <flux:icon name="arrow-uturn-left" variant="micro" class="mt-0.5 size-4 shrink-0 text-primary" />
            <div class="min-w-0 text-sm">
                <p class="font-bold text-primary">{{ __('tasks.show.returned_banner') }}</p>
                <p class="whitespace-pre-line text-secondary-dark dark:text-ink" dir="auto">{{ $this->task->returned_reason }}</p>
            </div>
        </div>
    @endif

    {{-- Content, then the details on the inline-end side once the page is wide. On a phone the details come first. --}}
    <div class="grid items-start gap-4 @4xl/detail:grid-cols-[minmax(0,1fr)_20rem]">
        <aside class="min-w-0 @4xl/detail:sticky @4xl/detail:top-4 @4xl/detail:col-start-2 @4xl/detail:row-start-1" aria-labelledby="task-properties-heading" data-test="task-properties">
            @include('tracking::pages.tasks._show-properties')
            @include('tracking::pages.tasks._show-related')
        </aside>

        <div class="grid min-w-0 gap-4 @4xl/detail:col-start-1 @4xl/detail:row-start-1">
            @if ($hasDescription || $canEditTask)
                @include('tracking::pages.tasks._show-details')
            @endif

            @include('tracking::pages.tasks._show-tabs')
        </div>
    </div>

    @if ($this->task->parent_task_id === null)
        @include('tracking::pages.tasks._show-subtasks-modal')
    @endif

    @include('tracking::pages.tasks._show-modals')

    @include('tracking::pages.tasks._show-delivery-modals')

    @if ($this->moveDestinations !== null)
        @include('tracking::pages.tasks._show-move-modal')
    @endif
</section>

