{{-- The status of a monthly update in one word or two (or "Not sent yet" / "Late"). --}}
@php
    $pillStatus = $update?->status;
    [$pillTone, $pillText] = match (true) {
        $pillStatus === null || $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::Draft => [($late ?? false) ? 'critical' : 'neutral', ($late ?? false) ? __('annual_plans.up.late') : __('annual_plans.up.not_sent')],
        $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::Sent => ['warn', $update->returned_to === 'officer' ? __('annual_plans.up.status_back_to_officer') : __('annual_plans.up.status_with_officer')],
        $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::OfficerApproved => ['active', __('annual_plans.up.status_with_meal')],
        $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::Reviewed => ['active', __('annual_plans.up.status_with_pm')],
        $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::Seen => ['good', __('annual_plans.up.status_complete')],
        $pillStatus === \Modules\Tracking\Enums\PlanUpdateStatus::Returned => ['critical', __('annual_plans.up.status_returned')],
    };
@endphp
<x-ui.chip :tone="$pillTone" :data-update-status="$pillStatus?->value ?? 'none'">{{ $pillText }}</x-ui.chip>
