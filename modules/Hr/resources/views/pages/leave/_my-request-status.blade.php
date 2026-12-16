{{-- A request's status in the table and on the phone cards (hc-hr's card-status): icon + words + shape, never colour. --}}
@if ($leave->isOverdue())
    <x-tag variant="late" :label="__('hr_leave.my.overdue')" />
@else
    <x-status :status="\Modules\Hr\Enums\LeaveRequestStatus::of($leave->status)" />
@endif
