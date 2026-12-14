<?php

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Assistant\AsksHrAssistant;
use Modules\Hr\Support\Assistant\HrAssistant;

/**
 * Ask HR: a question about your own leave or the coming holidays, answered
 * by the hub's AI from your own facts. Answers arrive from the "ai" queue;
 * the page checks every few seconds while one is pending. The conversation
 * is kept in the session and shared with the floating assistant panel
 * (AsksHrAssistant).
 */
new #[Layout('layouts::desk'), Title('hr_communications.titles.assistant')] class extends Component {
    use AsksHrAssistant;

    public function mount(HrAssistant $assistant): void
    {
        abort_unless($this->mayAsk($assistant), 403);
        $this->loadConversation();
    }
}; ?>

<x-desk.register heading-id="hr-assistant-heading" :title="__('hr_communications.titles.assistant')">
    <x-slot:figures>{{ __('hr_communications.assistant.intro') }}</x-slot:figures>

    <div class="grid max-w-3xl gap-6" data-assistant-page @if ($this->waiting()) wire:poll.3s="collect" @endif>
        @foreach ($exchanges as $index => $exchange)
            <div class="grid gap-2" wire:key="exchange-{{ $exchange['key'] }}">
                <p class="justify-self-end rounded-lg bg-secondary-soft px-4 py-2 dark:bg-surface-2" dir="auto">{{ $exchange['question'] }}</p>
                <div class="rounded-lg border border-secondary-soft px-4 py-2 dark:border-line" aria-live="polite">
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

        <form wire:submit="ask" class="grid gap-3" novalidate>
            <x-ui.form-textarea :label="__('hr_communications.assistant.question')" wire:model="question" rows="3" :maxlength="HrAssistant::MaxQuestion" :help="__('hr_communications.assistant.privacy')" required />
            <div>
                <x-button type="submit" variant="primary" data-test="hr-assistant-ask">{{ __('hr_communications.assistant.ask') }}</x-button>
            </div>
        </form>
    </div>
</x-desk.register>
