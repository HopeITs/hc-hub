@php
    $proofreader = app(\Modules\MediaRequests\Support\Assistant\Proofreader::class);
    // Phase 7 (UI_SWITCH_MEDIA): the check, use and dismiss buttons on hc-hr's own <x-button>.
    $hcLook = (bool) config('ui-switch.media');
@endphp

{{-- Text check for one field: the result is shown escaped and only fills the field when accepted. --}}
@if ($proofreader->isAvailable())
    <div class="mt-1 space-y-2">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            @if ($hcLook)
                <x-button variant="quiet" size="sm" icon="check-circle" wire:click="proofread('{{ $field }}')" target="proofread">
                    <span wire:loading.remove wire:target="proofread">{{ __('media_requests_assistant.check') }}</span>
                    <span wire:loading wire:target="proofread">{{ __('media_requests_assistant.checking') }}</span>
                </x-button>
            @else
            <flux:button type="button" size="sm" variant="ghost" icon="check-circle" wire:click="proofread('{{ $field }}')" wire:loading.attr="disabled" wire:target="proofread">
                <span wire:loading.remove wire:target="proofread">{{ __('media_requests_assistant.check') }}</span>
                <span wire:loading wire:target="proofread">{{ __('media_requests_assistant.checking') }}<span class="mreq-dots" aria-hidden="true"><i></i><i></i><i></i></span></span>
            </flux:button>
            @endif
            <flux:text size="sm">{{ __('media_requests_assistant.privacy') }}</flux:text>
        </div>

        @if ($proofreadField === $field && $proofreadResult !== [])
            <div class="wizard-in space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" wire:key="proofread-{{ $field }}">
                @if ($proofreadResult['error'] !== null)
                    <flux:text size="sm">{{ __('media_requests_assistant.error.'.$proofreadResult['error']) }}</flux:text>
                @endif

                @if ($proofreadResult['corrected'] === $proofreadResult['original'])
                    @if ($proofreadResult['error'] === null)
                        <flux:text size="sm">{{ __('media_requests_assistant.no_changes') }}</flux:text>
                    @endif
                @else
                    <div>
                        <flux:heading size="sm">{{ __('media_requests_assistant.corrected') }}</flux:heading>
                        <p class="mt-1 whitespace-pre-line text-sm" dir="auto">{{ $proofreadResult['corrected'] }}</p>
                    </div>
                @endif

                @if ($proofreadResult['summary'] !== '')
                    <flux:text size="sm">{{ $proofreadResult['summary'] }}</flux:text>
                @endif

                @if ($proofreadResult['changes'] !== [])
                    <div>
                        <flux:heading size="sm">{{ __('media_requests_assistant.changes') }}</flux:heading>
                        <ul class="mt-1 list-disc space-y-1 ps-5 text-sm" dir="auto">
                            @foreach ($proofreadResult['changes'] as $change)
                                <li>{{ $change['before'] }} → {{ $change['after'] }} <span class="text-zinc-500">{{ $change['note'] }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($proofreadResult['suggestions'] !== [])
                    <div>
                        <flux:heading size="sm">{{ __('media_requests_assistant.suggestions') }}</flux:heading>
                        <ul class="mt-1 list-disc space-y-1 ps-5 text-sm" dir="auto">
                            @foreach ($proofreadResult['suggestions'] as $suggestion)
                                <li>{{ $suggestion }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="flex flex-wrap items-center gap-2">
                    @if ($hcLook)
                        @if ($proofreadResult['corrected'] !== $proofreadResult['original'])
                            <x-button size="sm" wire:click="acceptProofread">{{ __('media_requests_assistant.use') }}</x-button>
                        @endif
                        <x-button variant="quiet" size="sm" wire:click="dismissProofread">{{ __('media_requests_assistant.dismiss') }}</x-button>
                    @else
                    @if ($proofreadResult['corrected'] !== $proofreadResult['original'])
                        <flux:button type="button" size="sm" variant="primary" wire:click="acceptProofread">{{ __('media_requests_assistant.use') }}</flux:button>
                    @endif
                    <flux:button type="button" size="sm" variant="ghost" wire:click="dismissProofread">{{ __('media_requests_assistant.dismiss') }}</flux:button>
                    @endif
                    <flux:text size="sm">{{ trans_choice('media_requests_assistant.left', $proofreader->remaining(auth()->user())) }}</flux:text>
                </div>
            </div>
        @endif
    </div>
@endif
