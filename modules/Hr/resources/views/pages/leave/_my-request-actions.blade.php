{{--
    A row's buttons (hc-hr's MyLeaveRequestTable::leaveActions), shared by the
    table and the phone cards: details always; edit and delete while pending,
    when the viewer may (hc-hr shows them to everyone; here a missing
    leaves.update would end on a 403); cancel on a leave the viewer may cancel.
--}}
@php
    $isPending = $leave->status === \Modules\Hr\Enums\LeaveRequestStatus::Pending->value;
    $iconButton = 'inline-flex cursor-pointer items-center justify-center p-2 max-sm:min-h-11 max-sm:min-w-11';
@endphp
<button type="button" class="{{ $iconButton }}" aria-label="{{ __('hr_leave.my.table.view') }}" wire:click="openDetails({{ $leave->id }})" data-leave-view="{{ $leave->id }}">
    <svg class="size-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12s3.75-6.75 9.75-6.75S21.75 12 21.75 12s-3.75 6.75-9.75 6.75S2.25 12 2.25 12z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
</button>
@if ($isPending && auth()->user()->can('update', $leave))
    <button type="button" class="{{ $iconButton }} text-ink-2" aria-label="{{ __('hr_leave.my.table.edit') }}" wire:click="openEditForm({{ $leave->id }})" data-leave-edit="{{ $leave->id }}">
        <svg class="size-5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m14.304 4.844 2.852 2.852M7 7H4a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1v-4.5m2.409-9.91a2.017 2.017 0 0 1 0 2.853l-6.844 6.844L8 14l.713-3.565 6.844-6.844a2.015 2.015 0 0 1 2.852 0Z"/></svg>
    </button>
@endif
@if ($isPending && auth()->user()->can('delete', $leave))
    <button type="button" class="{{ $iconButton }}" aria-label="{{ __('hr_leave.my.table.delete') }}" wire:click="confirmWithdraw({{ $leave->id }})" data-leave-delete="{{ $leave->id }}">
        <svg class="size-4.5 text-ink-2" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 7h14m-9 3v8m4-8v8M10 3h4a1 1 0 0 1 1 1v3H9V4a1 1 0 0 1 1-1ZM6 7h12v13a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V7Z"/></svg>
    </button>
@endif
@if (! $isPending && auth()->user()->can('cancel', $leave))
    <button type="button" class="{{ $iconButton }} text-ink-2" aria-label="{{ __('hr_leave.cancel.action') }}" title="{{ __('hr_leave.cancel.action') }}" wire:click="confirmCancel({{ $leave->id }})" data-leave-cancel="{{ $leave->id }}">
        <x-ic name="x" class="size-4.5" />
    </button>
@endif
