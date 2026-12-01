@props(['status' => null, 'request' => null])

{{--
    A leave request's status as a word in a tinted chip (pending / accepted /
    rejected / cancelled). Given the request itself, a pending one also says
    "Awaiting HR" (manager approved an exceptional leave, T1) or "Overdue"
    (still undecided after its first day, T2).
--}}
@php
    $case = \Modules\Hr\Enums\LeaveRequestStatus::of($status ?? $request?->status);
    $tone = match ($case) {
        \Modules\Hr\Enums\LeaveRequestStatus::Accepted => \App\Enums\StatusTone::Good,
        \Modules\Hr\Enums\LeaveRequestStatus::Rejected => \App\Enums\StatusTone::Critical,
        \Modules\Hr\Enums\LeaveRequestStatus::Cancelled => \App\Enums\StatusTone::Neutral,
        default => \App\Enums\StatusTone::Warn,
    };
    $flag = match (true) {
        $request instanceof \Modules\Hr\Models\LeaveRequest && $request->awaitsHrApproval() => 'awaiting_hr',
        $request instanceof \Modules\Hr\Models\LeaveRequest && $request->isOverdue() => 'overdue',
        default => null,
    };
@endphp

<x-ui.enum-badge :case="$case" :label="$case->label()" :tone="$tone" {{ $attributes }} data-leave-status="{{ $case->value }}" />
@if ($flag === 'awaiting_hr')
    <flux:badge size="sm" color="sky" title="{{ __('hr_leave.status.awaiting_hr_long') }}" data-leave-flag="awaiting-hr">{{ __('hr_leave.status.awaiting_hr') }}</flux:badge>
@elseif ($flag === 'overdue')
    <flux:badge size="sm" color="red" data-leave-flag="overdue">{{ __('hr_leave.status.overdue') }}</flux:badge>
@endif
