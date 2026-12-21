{{-- Replying to, or editing, a message: above the composer until it is sent or Escape cancels. --}}
@if ($editing || $replyingTo)
    @php
        $barMessage = $editing ?? $replyingTo;
    @endphp
    <div class="mb-1.5 flex items-center gap-2 rounded-lg border-s-2 border-primary bg-surface-2 py-1 ps-2 pe-1"
         data-testid="{{ $editing ? 'chat-edit-bar' : 'chat-reply-bar' }}">
        @if ($editing)
            <svg class="size-4 shrink-0 text-brand-text" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
        @else
            <svg class="size-4 shrink-0 text-brand-text rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg>
        @endif
        <button type="button" x-on:click="jumpTo({{ $barMessage->id }})" class="min-w-0 flex-1 text-start">
            <span class="block truncate text-xs font-semibold text-brand-text">
                @if ($editing)
                    {{ __('hr_chat.ui.editing') }}
                @else
                    {{ __('hr_chat.ui.replying_to', ['name' => $replyingTo->sender_id === $viewerId ? __('hr_chat.ui.you') : $directory->nameOf($replyingTo->sender)]) }}
                @endif
            </span>
            <span class="block truncate text-xs text-ink-muted" dir="auto">{{ $directory->preview($barMessage) }}</span>
        </button>
        <x-button variant="ghost" size="sm" icon="x-mark" :loading="false" wire:click="{{ $editing ? 'cancelEdit' : 'cancelReply' }}"
                  class="shrink-0" :aria-label="__('hr_chat.ui.cancel')" :title="__('hr_chat.ui.cancel')" data-testid="chat-bar-cancel" />
    </div>
@endif
