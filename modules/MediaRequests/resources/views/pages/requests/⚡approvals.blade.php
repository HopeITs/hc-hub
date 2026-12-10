<?php

use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\MediaRequests\Support\MediaLists;

/*
 * Everything the signed-in person must act on now, grouped by the step they
 * take (program approval, media approval, result check, review, reply…). It
 * only reads: the step itself is taken on the request page, through
 * MediaRequestWorkflow. Each request is listed where the policy ability of
 * that step allows the viewer to act.
 */
new #[Layout('layouts::desk'), Title('media_requests_lists.approvals.title')] class extends Component {
    public function mount(): void
    {
        abort_unless(app(MediaLists::class)->canHaveItems(auth()->user()), 403);
    }

    /**
     * @return array<string, \Illuminate\Support\Collection<int, \Modules\MediaRequests\Models\MediaRequest>>
     */
    #[Computed]
    public function groups(): array
    {
        return app(MediaLists::class)->waitingOn(auth()->user());
    }
};
?>

@php
    $groups = $this->groups;
    $total = collect($groups)->sum(fn ($requests): int => $requests->count());
    $lists = app(\Modules\MediaRequests\Support\MediaLists::class);
    $muted = 'text-secondary-medium dark:text-ink-muted';
    // Phase 7 (UI_SWITCH_MEDIA): the waiting time on hc-hr's own <x-tag>.
    $hcLook = (bool) config('ui-switch.media');
    $date = fn (?\DateTimeInterface $value): string => $value?->translatedFormat(__('formats.date')) ?? '—';
@endphp

<x-desk.register heading-id="media-approvals-heading" :title="__('media_requests_lists.approvals.title')" :count="$total">
    @if ($groups === [])
        <x-ui.empty-state icon="inbox" :heading="__('media_requests_lists.approvals.empty.heading')" :body="__('media_requests_lists.approvals.empty.body')" data-test="approvals-empty" />
    @else
        <div class="flex flex-col gap-5">
            @foreach ($groups as $groupKey => $requests)
                <x-ui.panel :title="__('media_requests_lists.approvals.groups.'.$groupKey)" :count="$requests->count()" wire:key="approvals-{{ $groupKey }}" data-approval-group="{{ $groupKey }}">
                    <ul class="divide-y divide-panel-border">
                        @foreach ($requests as $request)
                            <li class="mreq-slide flex flex-wrap items-center justify-between gap-3 px-4 py-3" wire:key="approval-{{ $groupKey }}-{{ $request->id }}" data-media-request="{{ $request->id }}">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold" dir="auto">{{ $request->title }}</p>
                                    <p class="text-xs {{ $muted }}">
                                        <span dir="ltr">{{ $request->reference }}</span>
                                        @if ($request->requester)
                                            · <span dir="auto">{{ $request->requester->name }}</span>
                                        @endif
                                        @if ($request->program)
                                            · <span dir="auto">{{ $request->program->name }}</span>
                                        @endif
                                    </p>
                                </div>
                                <div class="flex items-center gap-2">
                                    @if ($request->needed_by)
                                        <span class="text-xs {{ $muted }}">{{ __('media_requests.fields.needed_by') }}: {{ $date($request->needed_by) }}</span>
                                    @endif
                                    @if ($request->status_changed_at && $hcLook)
                                        {{-- hc-hr: late waits are the red "late" tag; the rest a neutral tag with the clock. --}}
                                        <x-tag :variant="$lists->isLate($request) ? 'late' : 'soft'" :icon="$lists->isLate($request) ? null : 'clock'" :label="__('media_requests_lists.approvals.waiting_since', ['time' => $request->status_changed_at->diffForHumans(null, true)])" data-test="approval-waiting" />
                                    @elseif ($request->status_changed_at)
                                        <x-ui.chip :tone="$lists->isLate($request) ? 'critical' : 'neutral'" icon="clock" :class="$lists->isLate($request) ? 'mreq-late' : ''">{{ __('media_requests_lists.approvals.waiting_since', ['time' => $request->status_changed_at->diffForHumans(null, true)]) }}</x-ui.chip>
                                    @endif
                                    <x-ui.button tone="ghost" size="sm" icon="eye" :href="route('media-requests.show', $request)" wire:navigate :aria-label="__('common.view_name', ['name' => $request->title])" />
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.panel>
            @endforeach
        </div>
    @endif
</x-desk.register>
