<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Contracts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Support\Contracts\PositionSeats;
use Modules\Hr\Support\Leave\LeaveBalanceService;

/**
 * End a contract early: the date and reason are recorded, auto-renew goes off
 * and an approved amendment that would start after the end is cancelled. Dated
 * today or earlier, the contract goes inactive and its seat is released; dated
 * later, it runs until that night (R2-3, Contract::terminationEndsNow()).
 */
class TerminateContract
{
    /**
     * @param  array<string, mixed>  $data  terminated_at, termination_reason_id, reason_of_termination, leave_notice_at (optional: the day the notice was given, where annual leave stops accruing)
     */
    public function handle(Contract $contract, array $data, User $actor): Contract
    {
        Gate::forUser($actor)->authorize('update', $contract);

        Validator::make($data, [
            'terminated_at' => ['required', 'date', 'after_or_equal:'.$contract->start_date?->toDateString()],
            'termination_reason_id' => ['required', 'integer', Rule::exists('termination_reasons', 'id')],
            'reason_of_termination' => ['nullable', 'string', 'max:2000'],
            'leave_notice_at' => ['nullable', 'date', 'after_or_equal:'.$contract->start_date?->toDateString(), 'before_or_equal:terminated_at'],
        ], [], [
            'terminated_at' => __('hr_contracts.fields.terminated_at'),
            'termination_reason_id' => __('hr_contracts.fields.termination_reason_id'),
            'reason_of_termination' => __('hr_contracts.fields.reason_of_termination'),
            'leave_notice_at' => __('hr_contracts.fields.leave_notice_at'),
        ])->validate();

        return DB::transaction(function () use ($contract, $data): Contract {
            $held = PositionSeats::holdsSeat($contract->type, $contract->is_active);
            // A future date keeps the contract running (seat, card, roles) until
            // contracts:deactivate-expired ends it that night (R2-3).
            $endsNow = Contract::terminationEndsNow($data['terminated_at'], $data['termination_reason_id']);

            $contract->forceFill([
                'terminated_at' => $data['terminated_at'],
                'termination_reason_id' => (int) $data['termination_reason_id'],
                'reason_of_termination' => filled($data['reason_of_termination'] ?? null) ? $data['reason_of_termination'] : null,
                'is_active' => $endsNow ? false : $contract->is_active,
                'auto_renew' => false,
                'leave_notice_at' => filled($data['leave_notice_at'] ?? null) ? $data['leave_notice_at'] : null,
            ])->save();

            // Annual leave stops accruing on the notice date (2027 rules R3, R12).
            if ($contract->wasChanged('leave_notice_at') && $contract->leaveBalances()->exists()) {
                app(LeaveBalanceService::class)->update($contract);
            }

            if ($held && $endsNow) {
                PositionSeats::move($contract->position_id, null);
            }

            app(ContractAmendmentService::class)->cancelForEndedContract($contract);

            return $contract;
        });
    }
}
