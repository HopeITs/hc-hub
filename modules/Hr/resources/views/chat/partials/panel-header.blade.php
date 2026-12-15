{{-- A chat panel's top line: back, and where one is. Expects $title and $back (a wire:click); optional $titleId. --}}
<header class="flex items-center gap-2 border-b border-line px-3 py-2">
    <x-button variant="ghost" size="sm" :loading="false" wire:click="{{ $back }}" class="w-8 shrink-0 px-0"
              :aria-label="__('hr_chat.ui.back')" :title="__('hr_chat.ui.back')" data-testid="chat-back">
        <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
    </x-button>
    <h2 @isset($titleId) id="{{ $titleId }}" @endisset class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ $title }}</h2>
</header>
