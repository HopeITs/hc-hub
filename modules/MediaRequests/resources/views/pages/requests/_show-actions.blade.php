{{-- What this person may do now, and the approvals so far. Each button shows only when the policy allows the step. --}}
@php
    $primary = [
        ['approveProgram', 'check', 'primary'],
        ['approveMedia', 'check', 'primary'],
        ['claim', 'hand-raised', 'primary'],
        ['start', 'play', 'primary'],
        ['shareDraft', 'eye', 'neutral', 'work'],
        ['sendResult', 'paper-airplane', 'primary', 'work'],
        ['approveInternal', 'check', 'primary', 'reviewInternal'],
        ['returnToDesigner', 'arrow-uturn-left', 'neutral', 'reviewInternal'],
        ['approveResult', 'check', 'primary', 'reviewResult'],
        ['requestChanges', 'pencil-square', 'neutral', 'reviewResult'],
        ['markReady', 'archive-box', 'primary'],
        ['deliver', 'check-badge', 'primary'],
        ['approveText', 'check', 'primary', 'reviewText'],
        ['publish', 'megaphone', 'primary'],
        ['reply', 'paper-airplane', 'primary'],
        ['resume', 'play', 'primary'],
    ];
    $hcIcon = [
        'check' => 'check', 'hand-raised' => 'user', 'play' => 'play', 'eye' => 'eye', 'paper-airplane' => 'send',
        'arrow-uturn-left' => 'return', 'pencil-square' => 'pen', 'archive-box' => 'box', 'check-badge' => 'check-circle', 'megaphone' => 'send',
    ];
    $available = collect($primary)->filter(fn (array $step): bool => \Illuminate\Support\Facades\Gate::allows($step[3] ?? $step[0], $r));
@endphp

<x-ui.panel :title="__('media_requests.show.your_action')" data-test="request-actions">
    <div class="flex flex-col gap-3 p-4">
        @forelse ($available as [$step, $icon, $tone])
            <div class="flex flex-col gap-1" wire:key="action-{{ $step }}">
                <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('media_requests.steps.'.$step.'.intro') }}</p>
                @if ($hcLook)
                    {{-- hc-hr: the main step on the red primary button, the others outlined; icons from hc-hr's own set. --}}
                    <x-button :variant="$tone === 'primary' ? 'primary' : 'outline'" :icon="$hcIcon[$icon] ?? null" wire:click="act('{{ $step }}')" target="act('{{ $step }}')" data-test="act-{{ $step }}">{{ __('media_requests.steps.'.$step.'.title') }}</x-button>
                @else
                    <x-ui.button :tone="$tone" :icon="$icon" wire:click="act('{{ $step }}')" wire:loading.attr="disabled" wire:target="act('{{ $step }}')" data-test="act-{{ $step }}">{{ __('media_requests.steps.'.$step.'.title') }}</x-ui.button>
                @endif
            </div>
        @empty
            <p class="text-sm text-secondary-medium dark:text-ink-muted" data-test="no-action">
                @if ($owner === null)
                    {{ __('media_requests.show.closed') }}
                @elseif ($holder !== null || $owner !== null)
                    {{ __('media_requests.show.waiting_for', ['who' => $holder ?? __('media_requests.owners.'.$owner)]) }}
                @endif
            </p>
        @endforelse

        @if ($r->status === \Modules\MediaRequests\Enums\MediaRequestStatus::OnHold && $r->held_by)
            <p class="text-xs text-secondary-medium dark:text-ink-muted">{{ __('media_requests.show.held_by', ['who' => __('media_requests.owners.'.$r->held_by)]) }}</p>
        @endif
    </div>
</x-ui.panel>

<x-ui.panel :title="__('media_requests.show.approvals')" data-test="request-approvals">
    <dl class="flex flex-col gap-3 p-4 text-sm">
        <div>
            <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.owners.program_manager') }}</dt>
            <dd>
                @if (! $r->needs_program_approval)
                    {{ __('media_requests.show.not_required') }}
                @elseif ($r->program_approved_at)
                    {{ __('media_requests.show.approved_on', ['date' => $r->program_approved_at->translatedFormat(__('formats.date'))]) }}
                @else
                    {{ __('media_requests.show.pending') }}
                @endif
            </dd>
        </div>
        <div>
            <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.owners.media_manager') }}</dt>
            <dd>
                @if ($r->media_approved_at)
                    {{ __('media_requests.show.approved_on', ['date' => $r->media_approved_at->translatedFormat(__('formats.date'))]) }}
                @else
                    {{ __('media_requests.show.pending') }}
                @endif
            </dd>
        </div>
    </dl>
</x-ui.panel>
