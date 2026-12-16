{{--
    The chats list, shared by the dock's launcher and the full chat page.
    Expects: $chats, $colleagues, $found (messages), $search, $openAction (method taking a
    conversation id), $startAction (method taking a user id), and optionally
    $activeId (the chat open beside the list) and $emptyAction (new chat).
--}}
@php
    $activeId = $activeId ?? null;
@endphp

<div class="min-h-0 flex-1 overflow-y-auto px-1 pb-2" data-csb-exclude>
    @if ($search !== '' && ($chats->isNotEmpty() || $colleagues->isNotEmpty()))
        <p class="px-2 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">{{ __('hr_chat.ui.chats') }}</p>
    @endif

    @foreach ($chats as $item)
        {{-- Right-click, a long press or the ⋮ opens its options (chat.js). --}}
        <div class="group relative" wire:key="chat-row-{{ $item['id'] }}"
             data-chat-options="{{ json_encode(['id' => $item['id'], 'pinned' => $item['pinned'], 'muted' => $item['muted']]) }}">
        <button type="button" wire:click="{{ $openAction }}({{ $item['id'] }})" data-motion-close
                @class([
                    'flex w-full items-center gap-2.5 rounded-lg px-2 py-2 text-start hover:bg-surface-2',
                    'bg-surface-2' => $activeId === $item['id'],
                ])
                data-testid="chat-row">
            <x-hr::chat.avatar :item="$item" size="size-10" />
            <span class="min-w-0 flex-1">
                <span class="flex items-center gap-2">
                    <span class="min-w-0 flex-1 truncate text-sm {{ $item['unread'] > 0 ? 'font-bold text-ink' : 'font-semibold text-ink' }}">{{ $item['title'] }}</span>
                    @if ($item['muted'])
                        <svg class="size-3.5 shrink-0 text-ink-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('hr_chat.ui.muted') }}" data-testid="chat-muted"><path d="M8.7 3A6 6 0 0 1 18 8c0 2.7.4 4.6.9 6M17 17H3s3-2 3-9a4.7 4.7 0 0 1 .3-1.7M10.3 21a1.9 1.9 0 0 0 3.4 0M2 2l20 20"/></svg>
                    @endif
                    @if ($item['last_at'])
                        <span class="shrink-0 text-xs text-ink-faint md:group-hover:invisible">{{ \Modules\Hr\Support\ChatTime::listLabel($item['last_at']) }}</span>
                    @endif
                </span>
                <span class="flex items-center gap-2">
                    <span class="min-w-0 flex-1 truncate text-xs text-ink-muted" dir="auto">
                        @if ($item['last_mine'])<span class="text-ink-faint">{{ __('hr_chat.ui.you') }}:</span>@endif
                        {{ $item['last_preview'] }}
                    </span>
                    @if ($item['pinned'])
                        <svg class="size-3.5 shrink-0 text-ink-faint md:group-hover:invisible" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('hr_chat.ui.pinned') }}" data-testid="chat-pinned"><path d="M12 17v5M9 10.8a2 2 0 0 1-1.1 1.8l-1.8.9A2 2 0 0 0 5 15.2V17h14v-1.8a2 2 0 0 0-1.1-1.8l-1.8-.9a2 2 0 0 1-1.1-1.7V6h1a2 2 0 0 0 0-4H8a2 2 0 0 0 0 4h1z"/></svg>
                    @endif
                    @if ($item['unread'] > 0)
                        <span class="md:group-hover:invisible min-w-[18px] shrink-0 rounded-full px-1.5 text-center text-xs font-semibold text-white {{ $item['muted'] ? 'bg-ink-faint' : 'bg-primary' }}">{{ $item['unread'] }}</span>
                    @endif
                </span>
            </span>
        </button>
        <x-button variant="ghost" size="sm" icon="ellipsis-vertical" :loading="false" data-chat-options-button
                  class="absolute end-2 top-1/2 -translate-y-1/2 opacity-0 focus-visible:opacity-100 group-hover:opacity-100 max-md:hidden"
                  :aria-label="__('hr_chat.ui.chat_options')" :title="__('hr_chat.ui.chat_options')" aria-haspopup="menu" data-testid="chat-row-options" />
        </div>
    @endforeach

    {{-- While searching: colleagues there is no chat with yet. One tap starts it. --}}
    @if ($colleagues->isNotEmpty())
        <p class="px-2 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-ink-faint">{{ __('hr_chat.ui.colleagues') }}</p>
        @foreach ($colleagues as $person)
            <button type="button" wire:click="{{ $startAction }}({{ $person['id'] }})" wire:key="chat-colleague-{{ $person['id'] }}"
                    class="flex w-full items-center gap-2.5 rounded-lg px-2 py-2 text-start hover:bg-surface-2"
                    data-testid="chat-colleague">
                <img src="{{ $person['avatar'] }}" alt="" class="size-10 shrink-0 rounded-full object-cover">
                <span class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ $person['name'] }}</span>
            </button>
        @endforeach
    @endif

    @if ($found->isNotEmpty())
        <p class="px-2 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-ink-faint">{{ __('hr_chat.ui.messages') }}</p>
        @include('hr::chat.partials.found-messages')
    @endif

    @if ($chats->isEmpty() && $colleagues->isEmpty() && $found->isEmpty())
        <div class="flex flex-col items-center gap-2 px-6 py-10 text-center">
            <p class="text-sm font-semibold text-ink">{{ $search === '' ? __('hr_chat.ui.empty_title') : __('hr_chat.ui.no_matches') }}</p>
            @if ($search === '')
                <p class="text-sm text-ink-muted">{{ __('hr_chat.ui.empty_body') }}</p>
                @isset($emptyAction)
                    <button type="button" wire:click="{{ $emptyAction }}"
                            class="mt-2 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white">{{ __('hr_chat.ui.new_chat') }}</button>
                @endisset
            @endif
        </div>
    @endif
</div>
