{{-- The floating assistant's panel (Modules\Hr\Livewire\Assistant\Panel). --}}
<div class="flex min-h-0 flex-1 flex-col" x-on:assistant-panel-opened.window="$wire.refreshConversation()" @if ($this->waiting()) wire:poll.3s="collect" @endif>
    <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-4">
        @if ($exchanges === [])
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('hr_communications.assistant.intro') }}</p>
        @endif
        @foreach ($exchanges as $exchange)
            <div class="grid gap-2" wire:key="panel-exchange-{{ $exchange['key'] }}">
                <p class="justify-self-end rounded-lg bg-secondary-soft px-3 py-2 text-sm dark:bg-surface-2" dir="auto">{{ $exchange['question'] }}</p>
                <div class="rounded-lg border border-secondary-soft px-3 py-2 text-sm dark:border-line" aria-live="polite">
                    @if ($exchange['status'] === 'pending')
                        <p class="text-secondary-medium dark:text-ink-muted">{{ __('hr_communications.assistant.thinking') }}</p>
                    @elseif ($exchange['status'] === 'done')
                        <p class="whitespace-pre-line" dir="auto">{{ $exchange['text'] }}</p>
                    @else
                        <p class="text-status-critical">{{ __('hr_communications.assistant.failed') }}</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <form wire:submit="ask" class="grid gap-2 border-t border-secondary-soft p-3 dark:border-line" novalidate>
        <label for="assistant-panel-question" class="sr-only">{{ __('hr_communications.assistant.question') }}</label>
        <textarea id="assistant-panel-question" wire:model="question" rows="2" maxlength="{{ \Modules\Hr\Support\Assistant\HrAssistant::MaxQuestion }}" class="hc-field block w-full" placeholder="{{ __('hr_communications.assistant.question') }}" dir="auto"></textarea>
        @error('question') <p class="text-sm text-status-critical">{{ $message }}</p> @enderror
        <div class="flex items-center justify-between gap-2">
            <a href="{{ route('hr.assistant') }}" wire:navigate class="text-sm underline">{{ __('hr_communications.assistant.open_page') }}</a>
            <x-button type="submit" variant="primary" size="sm" data-test="assistant-panel-ask">{{ __('hr_communications.assistant.ask') }}</x-button>
        </div>
    </form>
</div>
