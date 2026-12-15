{{--
    The full chat page (Modules\Hr\Livewire\Chat\Page): the chats list and one open
    conversation side by side. On a phone each fills the screen in turn: the list,
    then the chat with a way back. data-chat-page makes the dock step aside.
--}}
<div data-chat-page class="mx-auto w-full max-w-6xl" data-testid="chat-page">
    <div class="flex overflow-hidden bg-surface-1 max-md:fixed max-md:inset-x-0 max-md:top-[var(--chat-top,0px)] max-md:h-[var(--chat-height,100dvh)] max-md:z-[9500] md:h-[calc(100dvh-11rem)] md:min-h-[28rem] md:rounded-xl md:border md:border-line">

        {{-- The list (the start side). --}}
        <aside @class(['flex w-full shrink-0 flex-col md:w-80 md:border-e md:border-line', 'max-md:hidden' => $conversationId])>
            @if ($creatingGroup)
                <livewire:hr.chat.new-group wire:key="chat-page-new-group" />
            @else
            <header class="flex items-center gap-2 border-b border-line px-3 py-2.5">
                <h1 class="flex-1 text-sm font-semibold text-ink">{{ __('hr_chat.ui.chats') }}</h1>
                <x-button variant="ghost" size="sm" icon="users" :loading="false" wire:click="showNewGroup" :aria-label="__('hr_chat.ui.new_group')" :title="__('hr_chat.ui.new_group')" data-testid="chat-new-group-open" />
                {{-- Back to the page the full view was opened from (no chat open needed). --}}
                <x-button variant="ghost" size="sm" :loading="false" x-data x-on:click="window.hcChatLeaveFullPage({{ Js::from(route('dashboard')) }})" class="w-8 px-0"
                          :aria-label="__('hr_chat.ui.leave_full_page')" :title="__('hr_chat.ui.leave_full_page')" data-testid="chat-page-leave">
                    <svg class="size-4 rtl:-scale-x-100 max-md:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 14h6v6M20 10h-6V4M14 10l7-7M3 21l7-7"/></svg>
                    <svg class="size-4 rtl:-scale-x-100 md:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </x-button>
            </header>
            <div class="px-3 py-2">
                <input type="search" wire:model.live.debounce.300ms="search"
                       placeholder="{{ __('hr_chat.ui.search_chats') }}" aria-label="{{ __('hr_chat.ui.search_chats') }}"
                       class="border border-line bg-surface-1 px-3 text-ink h-9 w-full rounded-full text-sm max-md:text-body">
                @error('search')
                    <p class="mt-1 text-sm text-brand-text" role="alert">{{ $message }}</p>
                @enderror
            </div>
            @include('hr::chat.partials.list', [
                'openAction' => 'select',
                'startAction' => 'startWith',
                'activeId' => $conversationId,
            ])
            @endif
        </aside>

        {{-- The open conversation. --}}
        <section @class(['flex min-w-0 flex-1 flex-col', 'max-md:hidden' => ! $conversationId])>
            @if ($conversationId)
                {{-- Every reactive prop is passed: one left out comes back as null
                     whenever this page re-renders, and the window's request fails. --}}
                <livewire:hr.chat.window :conversation-id="$conversationId" :open="true" mode="page"
                                      :mobile-active="true"
                                      wire:key="chat-page-window-{{ $conversationId }}" />
            @else
                <div class="flex flex-1 flex-col items-center justify-center gap-2 bg-surface-2 p-8 text-center">
                    <svg class="size-10 text-ink-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.5 7.2L4 21l1.8-5.2A8 8 0 1 1 21 12z"/></svg>
                    <p class="text-sm text-ink-muted">{{ __('hr_chat.ui.pick_chat') }}</p>
                </div>
            @endif
        </section>
    </div>
</div>
