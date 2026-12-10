<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Hr\Actions\Recruitment\RecruitmentApproverResolver;
use Modules\Hr\Enums\RecruitmentEventType;
use Modules\Hr\Enums\WorkflowInstanceStatus;
use Modules\Hr\Enums\WorkflowSkipReason;
use Modules\Hr\Enums\WorkflowStepKey;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentWorkflowDefinitionVersion;
use Modules\Hr\Models\RecruitmentWorkflowInstanceStep;
use Modules\Hr\Models\RecruitmentWorkflowStep;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentApprovalAwaiting;

/**
 * M3: retires the financial approval step of the recruitment workflow.
 *
 * Governorate HR reviews the money now, so a request runs on the manager and
 * governorate HR (and HR Syria for a governorate's direct opening).
 *
 * Workflow definitions are versioned, never rewritten: a running instance
 * points at the step rows of the version it started on, and its history has to
 * keep reading the same. So every definition whose active version still has
 * the financial step gets a new version without it, renumbered 1, 2, 3, and
 * the old version is only switched off — its step rows are left as they are.
 *
 * Requests already under review keep their old version, so their financial
 * step is skipped in place (`skip:4`, WorkflowSkipReason::StepRetired) with the
 * same StepSkipped event the workflow writes for any other skip. A request
 * waiting on finance right now moves on to governorate HR, who is told.
 *
 * Idempotent: a definition already on the new shape and a step already
 * skipped are left alone, so a second run changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** @var list<int> $toNotify instance step ids that became current */
        $toNotify = [];

        DB::transaction(function () use (&$toNotify): void {
            $this->retireFromDefinitions();
            $toNotify = $this->skipInRunningInstances();
        });

        // After the commit, and never allowed to undo it: a notice that fails
        // to send costs nothing, the pending list is read from the database.
        foreach ($toNotify as $stepId) {
            $this->notifyAssignee($stepId);
        }

        Log::info('Financial approval retired: '.count($toNotify).' running request(s) moved on to the next step.');
    }

    /**
     * Back to the versions with the financial step. Steps already skipped are
     * NOT restored: those requests went on without it, and putting a finance
     * decision back in front of them would rewrite what happened.
     */
    public function down(): void
    {
        DB::transaction(function (): void {
            RecruitmentWorkflowDefinitionVersion::query()
                ->where('is_active', true)
                ->whereDoesntHave('steps', fn ($steps) => $steps->where('step_key', WorkflowStepKey::FinanceApproval->value))
                ->get()
                ->each(function (RecruitmentWorkflowDefinitionVersion $current): void {
                    $previous = RecruitmentWorkflowDefinitionVersion::query()
                        ->where('definition_id', $current->definition_id)
                        ->where('version_no', (int) $current->version_no - 1)
                        ->whereHas('steps', fn ($steps) => $steps->where('step_key', WorkflowStepKey::FinanceApproval->value))
                        ->first();

                    // A definition that never had the step is not ours to touch.
                    if ($previous === null) {
                        return;
                    }

                    $current->forceFill(['is_active' => false])->save();
                    $previous->forceFill(['is_active' => true])->save();

                    // Kept when any request started on it: their history reads its steps.
                    if (! $current->workflowInstances()->exists()) {
                        $current->steps()->delete();
                        $current->delete();
                    }
                });
        });
    }

    /** A new active version without the financial step, for each definition that still has it. */
    private function retireFromDefinitions(): void
    {
        RecruitmentWorkflowDefinitionVersion::query()
            ->where('is_active', true)
            ->whereHas('steps', fn ($steps) => $steps->where('step_key', WorkflowStepKey::FinanceApproval->value))
            ->with('steps')
            ->lockForUpdate()
            ->get()
            ->each(function (RecruitmentWorkflowDefinitionVersion $old): void {
                $rules = (array) $old->rules_json;

                if (array_key_exists('normal_path', $rules)) {
                    $rules['normal_path'] = array_values(array_filter(
                        (array) $rules['normal_path'],
                        fn ($stop): bool => $stop !== 'finance',
                    ));
                }

                $versionNo = (int) RecruitmentWorkflowDefinitionVersion::query()
                    ->where('definition_id', $old->definition_id)
                    ->max('version_no') + 1;

                $old->forceFill(['is_active' => false])->save();

                $new = new RecruitmentWorkflowDefinitionVersion;
                $new->forceFill([
                    'definition_id' => $old->definition_id,
                    'version_no' => $versionNo,
                    'rules_json' => $rules,
                    'is_active' => true,
                    'published_at' => now(),
                ])->save();

                $order = 0;

                foreach ($old->steps->sortBy('step_order') as $step) {
                    if ((int) $step->step_key === WorkflowStepKey::FinanceApproval->value) {
                        continue;
                    }

                    RecruitmentWorkflowStep::query()->forceCreate([
                        'definition_version_id' => $new->getKey(),
                        'step_order' => ++$order,
                        'step_key' => $step->step_key,
                        'role_key' => $step->role_key,
                        'scope_rule' => $step->scope_rule,
                        'required_condition_json' => $step->required_condition_json,
                    ]);
                }
            });
    }

    /**
     * Skip every undecided financial step of a running instance; move the
     * instances that were waiting on it to the next step.
     *
     * @return list<int> ids of the instance steps that became current
     */
    private function skipInRunningInstances(): array
    {
        $reason = WorkflowSkipReason::StepRetired->value;
        $becameCurrent = [];

        RecruitmentWorkflowInstanceStep::query()
            ->whereNull('decision')
            ->where(fn ($query) => $query
                ->whereNull('decision_reason')
                ->orWhere('decision_reason', 'not like', 'skip:%'))
            ->whereHas('workflowStep', fn ($steps) => $steps->where('step_key', WorkflowStepKey::FinanceApproval->value))
            ->whereHas('workflowInstance', fn ($instances) => $instances->where('status', WorkflowInstanceStatus::Running->value))
            ->with(['workflowStep', 'workflowInstance.request'])
            ->lockForUpdate()
            ->get()
            ->each(function (RecruitmentWorkflowInstanceStep $finance) use ($reason, &$becameCurrent): void {
                $instance = $finance->workflowInstance;
                $request = $instance->request;

                $finance->forceFill([
                    'decision_reason' => 'skip:'.$reason,
                    'acted_at' => now(),
                ])->save();

                // The same shape as RecruitmentWorkflowInstanceService::recordSkippedStepEvent.
                $request->events()->create([
                    'request_version_id' => $instance->request_version_id,
                    'event_type' => RecruitmentEventType::StepSkipped->value,
                    'workflow_instance_id' => $instance->getKey(),
                    'workflow_step_id' => $finance->workflow_step_id,
                    'actor_role' => 'system',
                    'comment' => __('hr_recruitment.workflow_ui.step_retired_skipped'),
                    'meta' => ['skip_reason' => $reason],
                ]);

                if ((int) $instance->current_step_order !== (int) $finance->workflowStep->step_order) {
                    return;
                }

                $next = $instance->steps()
                    ->whereNull('decision')
                    ->where(fn ($query) => $query
                        ->whereNull('decision_reason')
                        ->orWhere('decision_reason', 'not like', 'skip:%'))
                    ->whereHas('workflowStep', fn ($steps) => $steps
                        ->where('step_order', '>', (int) $finance->workflowStep->step_order))
                    ->with('workflowStep')
                    ->get()
                    ->sortBy(fn (RecruitmentWorkflowInstanceStep $step): int => (int) $step->workflowStep->step_order)
                    ->first();

                // Finance is never the last stop of a normal request; if it
                // somehow was, the instance is left for HR to look at.
                if ($next === null) {
                    Log::warning('Retiring the financial step: no step after it.', ['workflow_instance_id' => $instance->getKey()]);

                    return;
                }

                $this->assign($request, $next);

                $instance->forceFill(['current_step_order' => (int) $next->workflowStep->step_order])->save();

                $request->events()->create([
                    'request_version_id' => $instance->request_version_id,
                    'event_type' => RecruitmentEventType::WorkflowAdvanced->value,
                    'workflow_instance_id' => $instance->getKey(),
                    'to_status' => (int) $request->status,
                    'actor_role' => 'system',
                    'meta' => [
                        'current_step_order' => (int) $next->workflowStep->step_order,
                        'skip_reason' => $reason,
                    ],
                ]);

                $becameCurrent[] = (int) $next->getKey();
            });

        return $becameCurrent;
    }

    /**
     * The approver as the workflow would find them today. A resolver that
     * finds nobody now never clears the person the step already had.
     */
    private function assign(RecruitmentRequest $request, RecruitmentWorkflowInstanceStep $step): void
    {
        $assignment = app(RecruitmentApproverResolver::class)->resolve($request, $step->workflowStep);

        if (! $assignment->isAssigned()) {
            return;
        }

        $step->forceFill([
            'assigned_role' => $assignment->role,
            'assigned_scope_type' => $assignment->scopeType,
            'assigned_scope_id' => $assignment->scopeId,
            'assigned_user_id' => $assignment->userId,
        ])->save();
    }

    private function notifyAssignee(int $stepId): void
    {
        try {
            $step = RecruitmentWorkflowInstanceStep::query()
                ->with(['workflowStep', 'assignedUser', 'workflowInstance.request'])
                ->find($stepId);

            if ($step?->assignedUser === null) {
                return;
            }

            $step->assignedUser->notify(new RecruitmentApprovalAwaiting(
                $step->workflowInstance->request,
                WorkflowStepKey::getLocalizedName((int) $step->workflowStep?->step_key)['value'] ?? null,
            ));
        } catch (Throwable $exception) {
            Log::warning('Retiring the financial step: the new approver could not be notified.', [
                'workflow_instance_step_id' => $stepId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
};
