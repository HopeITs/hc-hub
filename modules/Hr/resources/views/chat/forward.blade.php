{{--
    "Forward to…" (Modules\Hr\Livewire\Chat\Forward): over the whole page, so it
    fits whether the chat is a small window in the dock or the full chat page.
--}}
<div>
    @if ($open)
        <div class="fixed inset-0 z-[9750] flex items-center justify-center bg-black/50 md:p-4"
             x-data x-on:keydown.escape.window="$wire.close()" x-on:click.self="$wire.close()"
             role="dialog" aria-modal="true" aria-labelledby="chat-forward-title" data-testid="chat-forward">
            <div class="flex max-h-[min(36rem,100dvh)] w-full flex-col overflow-hidden border-line-strong bg-surface-1 max-md:fixed max-md:inset-x-0 max-md:top-[var(--chat-top,0px)] max-md:h-[var(--chat-height,100dvh)] max-md:max-h-none md:max-w-md md:rounded-xl md:border">
                <header class="flex items-center gap-2 border-b border-line px-3 py-2">
                    <div class="min-w-0 flex-1">
                        <p id="chat-forward-title" class="text-sm font-semibold text-ink">{{ __('hr_chat.ui.forward_title') }}</p>
                        <p class="text-xs text-ink-faint">{{ trans_choice('hr_chat.ui.forward_count', $count, ['count' => $count]) }}</p>
                    </div>
                    <x-button variant="ghost" size="sm" icon="x-mark" :loading="false" wire:click="close" class="shrink-0"
                              :aria-label="__('hr_chat.ui.close')" :title="__('hr_chat.ui.close')" data-testid="chat-forward-close" />
                </header>

                <div class="px-3 py-2">
                    <input type="search" wire:model.live.debounce.300ms="search" x-init="$el.focus({ preventScroll: true })"
                           placeholder="{{ __('hr_chat.ui.search_chats') }}" aria-label="{{ __('hr_chat.ui.search_chats') }}"
                           class="border border-line bg-surface-1 px-3 text-ink h-9 w-full rounded-full text-sm max-md:text-body" data-testid="chat-forward-search">
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto px-1 pb-2" data-csb-exclude>
                    @forelse ($rows as $row)
                        <label wire:key="chat-forward-{{ $row['key'] }}" class="flex cursor-pointer items-center gap-2.5 rounded-lg px-2 py-2 hover:bg-surface-2" data-testid="chat-forward-target">
                            <x-hr::chat.avatar :item="$row['item']" size="size-9" />
                            <span class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ $row['title'] }}</span>
                            <input type="checkbox" class="hr-check" wire:model.live="targets" value="{{ $row['key'] }}">
                        </label>
                    @empty
                        <p class="px-6 py-10 text-center text-sm text-ink-muted">{{ __('hr_chat.ui.no_matches') }}</p>
                    @endforelse
                </div>

                <form wire:submit="send" class="flex flex-col gap-2 border-t border-line p-3">
                    @error('forward')
                        <p class="text-sm text-brand-text" role="alert">{{ $message }}</p>
                    @enderror
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-ink">
                        <input type="checkbox" wire:model="hideSender" class="hr-check" data-testid="chat-forward-hide">
                        {{ __('hr_chat.ui.hide_sender') }}
                    </label>
                    <input type="text" wire:model="comment" maxlength="{{ (int) config('chat.max_message_length') }}" dir="auto"
                           placeholder="{{ __('hr_chat.ui.forward_comment') }}" aria-label="{{ __('hr_chat.ui.forward_comment') }}"
                           class="h-9 w-full rounded-lg border border-line bg-surface-1 px-3 text-sm text-ink max-md:text-body" data-testid="chat-forward-comment">
                    <x-button type="submit" size="sm" full target="send" :disabled="$targets === []" data-testid="chat-forward-send">
                        {{ $targets === [] ? __('hr_chat.ui.forward_pick') : trans_choice('hr_chat.ui.forward_send', count($targets), ['count' => count($targets)]) }}
                    </x-button>
                </form>
            </div>
        </div>
    @endif
</div>
