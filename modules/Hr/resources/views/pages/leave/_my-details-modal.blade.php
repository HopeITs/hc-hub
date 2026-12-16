{{--
    A request's details on My leaves (hc-hr's leaveDetailsModal): the decision
    summary, who acts next, the request itself and HR's notes. Only the
    viewer's own requests (selectedLeave()).
--}}
@php
    $selectedLeave = $detailsModal ? $this->selectedLeave : null;
@endphp

<x-ui.modal wire:model.live="detailsModal" close="closeDetails" size="xl" :title="__('hr_leave.my.details_title')" :cancel-label="__('hr_leave.my.close')" data-leave-details>
    @if ($selectedLeave !== null)
        @php
            $detailsStatus = \Modules\Hr\Enums\LeaveRequestStatus::of($selectedLeave->status);
            $detailsContract = $selectedLeave->leaveBalance?->contract;
            $detailsPerDay = $detailsContract === null ? null : app(\Modules\Hr\Support\Leave\LeaveRequestPricing::class)->hoursPerDayFor($detailsContract);
        @endphp
        <div class="space-y-6" data-leave-details-body="{{ $selectedLeave->id }}">
            {{-- The decision summary (hc-hr's x-leave.decision-summary). --}}
            <div class="space-y-4">
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div class="rounded-surface border border-line-soft bg-soft p-4">
                        <dt class="text-small text-ink-2">{{ __('hr_leave.my.status') }}</dt>
                        <dd class="mt-1">@include('hr::pages.leave._my-request-status', ['leave' => $selectedLeave])</dd>
                    </div>
                    <div class="rounded-surface border border-line-soft bg-soft p-4">
                        <dt class="text-small text-ink-2">{{ __('hr_leave.my.request_date') }}</dt>
                        <dd class="mt-1 font-semibold text-ink"><bdi dir="ltr">{{ $selectedLeave->created_at?->format('d-m-Y H:i') ?? '—' }}</bdi></dd>
                    </div>
                    @if ($selectedLeave->approved_at)
                        <div class="rounded-surface border border-line-soft bg-soft p-4">
                            <dt class="text-small text-ink-2">{{ __('hr_leave.my.decision_date') }}</dt>
                            <dd class="mt-1 font-semibold text-ink"><bdi dir="ltr">{{ $selectedLeave->approved_at->format('d-m-Y H:i') }}</bdi></dd>
                        </div>
                    @endif
                </dl>

                @if ($detailsStatus === \Modules\Hr\Enums\LeaveRequestStatus::Rejected)
                    {{-- Neutral panel with a dashed edge (the "stopped" shape); the words say it was rejected. --}}
                    <div class="rounded-surface border-[1.5px] border-dashed border-ink-2 bg-card p-5" role="alert">
                        <div class="flex items-start gap-3">
                            <span class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-soft text-ink">
                                <svg class="size-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.22 7.22a.75.75 0 0 1 1.06 0L10 7.94l.72-.72a.75.75 0 1 1 1.06 1.06l-.72.72.72.72a.75.75 0 1 1-1.06 1.06L10 10.06l-.72.72a.75.75 0 0 1-1.06-1.06L8.94 9l-.72-.72a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                            </span>
                            <div class="min-w-0">
                                <h3 class="font-bold text-ink">{{ __('hr_leave.my.reject_reason') }}</h3>
                                <p class="mt-1 whitespace-pre-line break-words text-small text-ink-2">{{ $selectedLeave->reject_reason ?: '—' }}</p>
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            {{-- Who acts next, for every status. --}}
            <div class="rounded-xl border border-line-soft bg-soft p-4" data-leave-next-step>
                <h3 class="text-small text-ink-2">{{ __('hr_leave.my.next_step') }}</h3>
                <p class="mt-1 break-words font-semibold text-ink">{{ app(\Modules\Hr\Support\Leave\LeaveRequestNextStep::class)->describe($selectedLeave, auth()->user()) }}</p>
            </div>

            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-line-soft p-4">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.leave_type') }}</dt>
                    <dd class="mt-1 font-semibold text-ink">{{ $selectedLeave->leaveBalance?->leaveType?->name }}</dd>
                </div>
                <div class="rounded-xl border border-line-soft p-4">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.type') }}</dt>
                    <dd class="mt-1 font-semibold text-ink">{{ __('hr_leave.my.unit.'.($selectedLeave->type === 'hour' ? 'hour' : 'day')) }}</dd>
                </div>
                <div class="rounded-xl border border-line-soft p-4">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.period') }}</dt>
                    <dd class="mt-1 font-semibold text-ink">
                        @if ($selectedLeave->type === 'hour')
                            <bdi dir="ltr">{{ $selectedLeave->start_at->format('d-m-Y, H:i') }}</bdi>
                            <span aria-hidden="true">{{ __('hr_leave.my.range') }}</span>
                            <bdi dir="ltr">{{ $selectedLeave->end_at->format('H:i') }}</bdi>
                        @else
                            <bdi dir="ltr">{{ $selectedLeave->start_at->format('d-m-Y') }}</bdi>
                            <span aria-hidden="true">{{ __('hr_leave.my.range') }}</span>
                            <bdi dir="ltr">{{ $selectedLeave->end_at->format('d-m-Y') }}</bdi>
                        @endif
                    </dd>
                </div>
                <div class="rounded-xl border border-line-soft p-4">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.duration') }}</dt>
                    <dd class="mt-1 font-semibold text-ink">{{ \Modules\Hr\Support\Leave\LeaveFormat::duration($selectedLeave, $detailsPerDay, 'hr_leave.my.units') }}</dd>
                </div>
                <div class="rounded-xl border border-line-soft p-4 sm:col-span-2">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.alternative') }}</dt>
                    <dd class="mt-1 break-words font-semibold text-ink"><bdi>{{ $selectedLeave->alternativeEmployee?->name ?? '—' }}</bdi></dd>
                </div>
                <div class="rounded-xl border border-line-soft p-4 sm:col-span-2">
                    <dt class="text-small text-ink-2">{{ __('hr_leave.my.reason') }}</dt>
                    <dd class="mt-1 whitespace-pre-line break-words text-ink">{{ $selectedLeave->reason }}</dd>
                </div>
            </dl>

            {{-- HR's notes and objections on the request. --}}
            @if ($selectedLeave->notes->isNotEmpty())
                <div class="grid">
                    <div class="col-span-full" data-leave-hr-notes>
                        <p class="text-small text-ink-2">{{ __('hr_leave.my.notes_title') }}</p>
                        <ul class="mt-1 flex flex-col gap-2">
                            @foreach ($selectedLeave->notes as $note)
                                <li class="rounded-control border border-line-soft bg-soft px-3 py-2" wire:key="leave-note-{{ $note->id }}">
                                    <p class="text-caption text-ink-2">
                                        <span @class(['font-semibold', 'text-primary' => $note->kind === 'objection'])>{{ __('hr_leave.my.note_kind.'.($note->kind === 'objection' ? 'objection' : 'note')) }}</span>
                                        · <bdi>{{ $note->author?->name ?? __('hr_leave.my.na') }}</bdi>
                                        · <bdi dir="ltr">{{ $note->created_at->format('d-m-Y, H:i') }}</bdi>
                                    </p>
                                    <p class="mt-1 whitespace-pre-line break-words text-ink">{{ $note->body }}</p>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
        </div>
    @endif
</x-ui.modal>
