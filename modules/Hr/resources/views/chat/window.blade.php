{{--
    One chat in the dock (Modules\Hr\Livewire\Chat\Window): a small tab when
    minimised; the conversation when open. On a phone only the latest opened
    chat shows, filling the screen, until it is closed.

    Each message has a menu: the ⋮ button on hover, a right-click, or a long
    press on a phone (reply, forward, copy, edit, select, delete). While
    selecting, a click picks messages and a bar replaces the composer.
--}}
@php
    $onPage = $mode === 'page';
@endphp
<div @class([
        'flex min-h-0 flex-1 flex-col' => $onPage,
        '@container/chat-tab md:min-w-10 md:shrink md:grow-0 md:basis-44' => ! $onPage && ! $open,
        'md:shrink-0' => ! $onPage && $open,
        'max-md:hidden' => ! $onPage && ! $mobileActive,
     ])
     {{-- chat.js finds the chat here: its "typing…" signal and the notice check. --}}
     data-chat-conversation="{{ $conversationId }}"
     data-chat-open="{{ ($open || $onPage) ? '1' : '0' }}"
     data-testid="chat-window">
    @if ($summary)
        @if (! $open && ! $onPage)
            {{-- The minimised tab: a red line and a count when something is unread. It shrinks as chats are
                 added: the name shortens, then the close moves onto the corner (on hover), then only the photo is left. --}}
            <div class="group relative flex h-10 w-full items-center gap-2 rounded-xl border bg-surface-1 ps-2 pe-1 max-md:hidden @max-[7.5rem]/chat-tab:pe-2 @max-[4.5rem]/chat-tab:px-0
                        {{ $summary['unread'] > 0 && ! $summary['muted'] ? 'border-primary border-t-[3px]' : 'border-line' }}"
                 data-testid="chat-tab">
                <button type="button" wire:click="$parent.toggle({{ $conversationId }})"
                        class="flex h-full min-w-0 flex-1 items-center gap-2 text-start @max-[4.5rem]/chat-tab:justify-center"
                        title="{{ $summary['title'] }}"
                        aria-label="{{ __('hr_chat.ui.open_chat', ['name' => $summary['title']]) }}">
                    <x-hr::chat.avatar :item="$summary" size="size-6" />
                    <span class="min-w-0 flex-1 truncate text-sm @max-[4.5rem]/chat-tab:hidden {{ $summary['unread'] > 0 ? 'font-bold text-ink' : 'font-semibold text-ink' }}"
                          data-chat-when-not-typing="{{ $conversationId }}">{{ $summary['title'] }}</span>
                    <span class="min-w-0 flex-1 truncate text-sm font-semibold text-brand-text @max-[4.5rem]/chat-tab:hidden" hidden
                          data-chat-when-typing="{{ $conversationId }}">{{ __('hr_chat.ui.typing') }}</span>
                    @if ($summary['unread'] > 0)
                        <span class="min-w-[18px] rounded-full px-1.5 text-center text-xs font-semibold text-white @max-[7.5rem]/chat-tab:absolute @max-[7.5rem]/chat-tab:end-0 @max-[7.5rem]/chat-tab:top-0 @max-[7.5rem]/chat-tab:px-1 {{ $summary['muted'] ? 'bg-ink-faint' : 'bg-primary' }}">{{ $summary['unread'] }}</span>
                    @endif
                </button>
                <button type="button" wire:click="$parent.close({{ $conversationId }})"
                        class="grid size-7 shrink-0 place-items-center rounded-full text-ink-faint hover:bg-surface-2 hover:text-ink
                               @max-[7.5rem]/chat-tab:pointer-events-none @max-[7.5rem]/chat-tab:absolute @max-[7.5rem]/chat-tab:end-0 @max-[7.5rem]/chat-tab:top-0 @max-[7.5rem]/chat-tab:size-[18px] @max-[7.5rem]/chat-tab:bg-surface-2 @max-[7.5rem]/chat-tab:text-ink @max-[7.5rem]/chat-tab:opacity-0
                               group-hover:pointer-events-auto! group-hover:opacity-100! focus-visible:pointer-events-auto! focus-visible:opacity-100!"
                        data-testid="chat-tab-close"
                        aria-label="{{ __('hr_chat.ui.close') }}" title="{{ __('hr_chat.ui.close') }}">
                    <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                </button>
            </div>
        @else
            <section x-data="chatWindow" @if (! $onPage) role="dialog" aria-modal="false" @endif aria-label="{{ $summary['title'] }}"
                     {{-- Drop files anywhere on the chat to attach them. --}}
                     x-on:dragover.prevent="dragging = true" x-on:dragleave.self="dragging = false"
                     x-on:drop.prevent="dragging = false; addFiles($event.dataTransfer.files)"
                     x-on:keydown.escape.window="selecting && ! menu && stopSelecting()"
                     :class="dragging && 'ring-2 ring-primary ring-inset'"
                     @class([
                         'relative flex flex-col overflow-hidden bg-surface-1',
                         'min-h-0 flex-1' => $onPage,
                         'border border-line max-md:fixed max-md:inset-x-0 max-md:top-[var(--chat-top,0px)] max-md:h-[var(--chat-height,100dvh)] max-md:z-[9550] md:h-[min(26rem,calc(100dvh-7rem))] md:w-[18.5rem] md:rounded-xl' => ! $onPage,
                     ])
                     @if (! $onPage) data-motion-panel @endif
                     data-testid="chat-open">

                <header class="flex items-center gap-2 border-b border-line bg-surface-1 px-2 py-1.5"
                        data-chat-options="{{ json_encode(['id' => $conversationId, 'pinned' => $summary['pinned'], 'muted' => $summary['muted'], 'search' => true]) }}">
                    {{-- Phone: back to the chats list on the full page; from the dock, to the page (the chat stays on the bar). --}}
                    <x-button variant="ghost" size="sm" :loading="false" wire:click="$parent.{{ $onPage ? 'showList' : 'minimize('.$conversationId.')' }}" class="w-8 shrink-0 px-0 md:hidden"
                              :aria-label="__('hr_chat.ui.back')" :title="__('hr_chat.ui.back')" data-testid="chat-phone-back">
                        <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                    </x-button>
                    <x-hr::chat.avatar :item="$summary" size="size-8" />
                    <div class="min-w-0 flex-1">
                        @if ($isGroup)
                            <button type="button" wire:click="showInfo" dir="auto" aria-label="{{ __('hr_chat.ui.group_info') }}: {{ $summary['title'] }}" title="{{ __('hr_chat.ui.group_info') }}"
                                    class="block max-w-full truncate text-start text-sm font-semibold text-ink hover:underline" data-testid="chat-group-open">{{ $summary['title'] }}</button>
                        @else
                            <p class="truncate text-sm font-semibold text-ink">{{ $summary['title'] }}</p>
                        @endif
                        {{-- Status line: typing… beats online, online beats last seen. --}}
                        <p class="truncate text-xs text-brand-text" hidden data-chat-when-typing="{{ $conversationId }}" data-testid="chat-typing">
                            @if ($isGroup)
                                <span data-chat-typing-name="{{ $conversationId }}" data-template="{{ __('hr_chat.ui.typing_named', ['name' => ':name']) }}"></span>
                            @else
                                {{ __('hr_chat.ui.typing') }}
                            @endif
                        </p>
                        <div data-chat-when-not-typing="{{ $conversationId }}">
                            @if ($isGroup)
                                <p class="truncate text-xs text-ink-faint">{{ trans_choice('hr_chat.ui.members', $summary['members'], ['count' => $summary['members']]) }}</p>
                            @elseif (! $summary['other_active'])
                                <p class="truncate text-xs text-ink-faint">{{ __('hr_chat.ui.deactivated') }}</p>
                            @else
                                <p class="truncate text-xs text-status-good" hidden
                                   data-chat-when-online="{{ (int) $summary['other_user_id'] }}" data-testid="chat-status-online">{{ __('hr_chat.ui.online') }}</p>
                                <p class="truncate text-xs text-ink-faint"
                                   data-chat-when-offline="{{ (int) $summary['other_user_id'] }}" data-testid="chat-status-last-seen">{{ $summary['other_last_seen'] }}</p>
                            @endif
                        </div>
                    </div>
                    <x-button variant="ghost" size="sm" icon="ellipsis-vertical" :loading="false" data-chat-options-button class="shrink-0"
                              :aria-label="__('hr_chat.ui.chat_options')" :title="__('hr_chat.ui.chat_options')" aria-haspopup="menu" data-testid="chat-options" />
                    @if ($onPage)
                        {{-- Back to where one was, with this chat as a tab on the dock again. --}}
                        <button type="button" x-on:click="backToDock({{ $conversationId }}, @js(route('dashboard')))"
                                class="grid size-8 place-items-center rounded-full text-ink-muted hover:bg-surface-2 hover:text-ink max-md:hidden"
                                aria-label="{{ __('hr_chat.ui.restore') }}" title="{{ __('hr_chat.ui.restore') }}" data-testid="chat-restore">
                            <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 14h6v6M20 10h-6V4M14 10l7-7M3 21l7-7"/></svg>
                        </button>
                    @else
                        <button type="button" x-on:click="maximize(@js(route('hr.chat', ['c' => $conversationId])))"
                                class="grid size-8 place-items-center rounded-full text-ink-muted hover:bg-surface-2 hover:text-ink max-md:hidden"
                                aria-label="{{ __('hr_chat.ui.maximize') }}" title="{{ __('hr_chat.ui.maximize') }}" data-testid="chat-maximize">
                            <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/></svg>
                        </button>
                        {{-- Minimise and close as one group (like the header's button group). --}}
                        <div class="flex shrink-0 items-center gap-0.5 rounded-[12px] bg-surface-2 p-0.5" role="group" data-testid="chat-window-controls">
                            <button type="button" wire:click="$parent.minimize({{ $conversationId }})" data-motion-close
                                    class="grid size-7 place-items-center rounded-[10px] text-ink-muted hover:bg-surface-1 hover:text-ink max-md:hidden"
                                    aria-label="{{ __('hr_chat.ui.minimize') }}" title="{{ __('hr_chat.ui.minimize') }}">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"/></svg>
                            </button>
                            <button type="button" wire:click="$parent.close({{ $conversationId }})" data-motion-close
                                    class="grid size-7 place-items-center rounded-[10px] text-ink-muted hover:bg-surface-1 hover:text-ink"
                                    aria-label="{{ __('hr_chat.ui.close') }}" title="{{ __('hr_chat.ui.close') }}">
                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                            </button>
                        </div>
                    @endif
                </header>

                <div x-ref="scroller" x-on:scroll.passive="onScroll()"
                     class="min-h-0 flex-1 overflow-y-auto bg-surface-2 px-2.5 py-2" data-csb-exclude
                     aria-live="polite" aria-relevant="additions">
                    @if ($hasOlder)
                        <div class="mb-2 flex justify-center">
                            <button type="button" x-on:click="older()"
                                    class="rounded-full bg-surface-1 px-3 py-1 text-xs font-semibold text-ink-muted hover:text-ink">{{ __('hr_chat.ui.older') }}</button>
                        </div>
                    @endif

                    @php
                        $previous = null;
                    @endphp
                    @forelse ($messages as $message)
                        @if (\Modules\Hr\Livewire\Chat\Window::startsNewDay($previous, $message))
                            <div class="my-2 flex justify-center" wire:key="day-{{ $message->id }}">
                                <span class="rounded-full bg-surface-1 px-2.5 py-0.5 text-xs text-ink-muted">{{ \Modules\Hr\Support\ChatTime::dayLabel($message->created_at) }}</span>
                            </div>
                        @endif

                        @if ($message->isService())
                            <p class="my-1.5 text-center text-xs text-ink-faint" wire:key="m-{{ $message->id }}">{{ $directory->serviceText($message) }}</p>
                        @else
                            @php
                                $mine = $message->sender_id === $viewerId;
                            @endphp
                            <div class="group mb-1 flex items-center gap-0.5 {{ $mine ? 'justify-end' : 'justify-start' }}" wire:key="m-{{ $message->id }}" data-testid="chat-message"
                                 data-chat-message-id="{{ $message->id }}"
                                 data-chat-menu="{{ json_encode([
                                     'id' => $message->id,
                                     'edit' => $canSend && \Modules\Hr\Livewire\Chat\Window::editable($message),
                                     'everyone' => $mine || $canDeleteOthers,
                                     'copy' => (string) $message->body !== '',
                                 ]) }}"
                                 x-on:contextmenu.prevent="openMenu($event)"
                                 x-on:click.capture="selectClick($event)"
                                 :class="selecting && `cursor-pointer rounded-[12px] ${isSelected({{ $message->id }}) ? 'bg-surface-1/60' : ''}`"
                                 {{-- iPhones send no contextmenu: a long press is timed here. --}}
                                 x-on:touchstart.passive="pressStart($event)" x-on:touchmove.passive="pressCancel()" x-on:touchend="pressEnd($event)" x-on:touchcancel="pressCancel()">
                                <input type="checkbox" x-show="selecting" x-cloak :checked="isSelected({{ $message->id }})"
                                       class="hr-check mx-1 shrink-0 {{ $mine ? 'me-auto' : '' }}" aria-label="{{ __('hr_chat.ui.select') }}">
                                @if ($mine)
                                    @include('hr::chat.partials.message-menu-button')
                                @endif
                                <div data-chat-bubble class="min-w-0 max-w-[85%] rounded-[12px] px-2.5 pb-1 pt-1.5 text-sm leading-relaxed data-[chat-found]:ring-2 data-[chat-found]:ring-ink-faint max-md:select-none
                                            {{-- Own messages: dark silver, not brand red (too loud for a whole thread). --}}
                                            {{ $mine ? 'bg-grey-ink-muted text-white' : 'bg-surface-1 text-ink' }}">
                                    @if ($isGroup && ! $mine)
                                        <p class="text-xs font-semibold text-brand-text">{{ $directory->nameOf($message->sender) }}</p>
                                    @endif
                                    @if ($message->isForwarded())
                                        <p class="text-xs font-semibold {{ $mine ? 'text-white/90' : 'text-brand-text' }}">
                                            {{ __('hr_chat.ui.forwarded_from', ['name' => $directory->nameOf($message->forwardedFrom)]) }}
                                        </p>
                                    @endif
                                    @if ($message->replyTo)
                                        {{-- The message this answers: click to go to it. --}}
                                        <button type="button" x-on:click="jumpTo({{ $message->replyTo->id }})"
                                                class="mb-1 block w-full min-w-32 rounded-[8px] border-s-2 px-2 py-1 text-start {{ $mine ? 'border-white/70 bg-white/12 hover:bg-white/20' : 'border-primary bg-surface-2 hover:bg-hover' }}"
                                                data-testid="chat-reply-quote">
                                            <span class="block truncate text-xs font-semibold {{ $mine ? 'text-white' : 'text-brand-text' }}">
                                                {{ $message->replyTo->sender_id === $viewerId ? __('hr_chat.ui.you') : $directory->nameOf($message->replyTo->sender) }}
                                            </span>
                                            <span class="block truncate text-xs {{ $mine ? 'text-white/80' : 'text-ink-muted' }}" dir="auto">{{ $directory->preview($message->replyTo) }}</span>
                                        </button>
                                    @endif
                                    @if ((string) $message->body !== '')
                                        <p class="whitespace-pre-line break-words" dir="auto" data-chat-text>{{ $message->body }}</p>
                                    @endif
                                    @foreach ($message->attachments as $attachment)
                                        @php
                                            $fileUrl = route('hr.chat.files.show', $attachment->id);
                                        @endphp
                                        @if ($attachment->thumbnail_path)
                                            {{-- A photo: its preview; click for full size over the page. --}}
                                            <button type="button" x-on:click="lightbox = @js($fileUrl)"
                                                    class="mt-1 block overflow-hidden rounded-[10px]"
                                                    aria-label="{{ __('hr_chat.ui.open_photo') }}" data-testid="chat-photo">
                                                {{-- A set width (and the photo's shape) so the space exists before it
                                                     loads: with no size a lazy image is never "in view" and never loads. --}}
                                                <img src="{{ $fileUrl }}?thumb=1" alt="{{ $attachment->original_name }}" loading="lazy"
                                                     class="block max-h-60 w-60 max-w-full bg-surface-2 object-cover"
                                                     @if ($attachment->width && $attachment->height) style="aspect-ratio: {{ $attachment->width }} / {{ $attachment->height }}" @endif>
                                            </button>
                                        @else
                                            {{-- Any other file: a card that downloads it. --}}
                                            <a href="{{ $fileUrl }}" download
                                               class="mt-1 flex items-center gap-2 rounded-[10px] px-2 py-1.5 {{ $mine ? 'bg-white/12 hover:bg-white/20' : 'bg-surface-2 hover:bg-surface-2' }}"
                                               aria-label="{{ __('hr_chat.ui.download', ['name' => $attachment->original_name]) }}" data-testid="chat-file">
                                                <svg class="size-6 shrink-0 {{ $mine ? 'text-white' : 'text-brand-text' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3 3 3-3"/></svg>
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate text-xs font-semibold" dir="auto">{{ $attachment->original_name }}</span>
                                                    <span class="block text-xs {{ $mine ? 'text-white/75' : 'text-ink-faint' }}">{{ \Illuminate\Support\Number::fileSize($attachment->size, precision: 1) }}</span>
                                                </span>
                                            </a>
                                        @endif
                                    @endforeach
                                    <p class="mt-0.5 flex items-center justify-end gap-1 text-xs {{ $mine ? 'text-white/80' : 'text-ink-faint' }}">
                                        @if ($message->edited_at)<span>{{ __('hr_chat.ui.edited') }}</span>@endif
                                        <span>{{ \Modules\Hr\Support\ChatTime::time($message->created_at) }}</span>
                                        @if ($mine)
                                            @if ($message->id <= $readUpTo)
                                                {{-- ✓✓ read (by the other person; in a group, by anyone). --}}
                                                <svg class="size-3.5" viewBox="0 0 28 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('hr_chat.ui.read') }}" data-testid="chat-read"><path d="M18 6 7 17l-5-5"/><path d="M26 6 15 17l-1.5-1.5"/></svg>
                                            @else
                                                <svg class="size-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('hr_chat.ui.sent') }}" data-testid="chat-sent"><path d="M20 6 9 17l-5-5"/></svg>
                                            @endif
                                        @endif
                                    </p>
                                </div>
                                @unless ($mine)
                                    @include('hr::chat.partials.message-menu-button')
                                @endunless
                            </div>
                        @endif
                        @php
                            $previous = $message;
                        @endphp
                    @empty
                        <p class="py-10 text-center text-sm text-ink-faint">{{ __('hr_chat.ui.say_hello') }}</p>
                    @endforelse
                </div>

                {{-- A photo at full size, over the whole page; Escape or a click closes it. --}}
                <template x-teleport="body">
                    <div x-show="lightbox" x-cloak x-transition.opacity
                         x-on:click="lightbox = null" x-on:keydown.escape.window="lightbox = null"
                         class="fixed inset-0 z-[9800] flex items-center justify-center bg-black/85 p-4"
                         role="dialog" aria-modal="true" aria-label="{{ __('hr_chat.ui.open_photo') }}" data-testid="chat-lightbox">
                        <img :src="lightbox" alt="" class="max-h-full max-w-full rounded-[8px] object-contain" x-on:click.stop>
                        <button type="button" x-on:click="lightbox = null"
                                class="absolute end-4 top-4 grid size-10 place-items-center rounded-full bg-white/15 text-white hover:bg-white/25"
                                aria-label="{{ __('hr_chat.ui.close_photo') }}">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                        </button>
                    </div>
                </template>

                @include('hr::chat.partials.message-menu')

                {{-- Selecting messages: how many, Forward, Cancel (in place of the composer). --}}
                <div x-show="selecting" x-cloak class="flex items-center gap-2 border-t border-line bg-surface-1 px-2 py-1.5" data-testid="chat-select-bar">
                    <x-button variant="ghost" size="sm" icon="x-mark" :loading="false" x-on:click="stopSelecting()" class="shrink-0"
                              :aria-label="__('hr_chat.ui.cancel')" :title="__('hr_chat.ui.cancel')" data-testid="chat-select-cancel" />
                    <p class="min-w-0 flex-1 truncate text-sm font-semibold text-ink" aria-live="polite"
                       x-text="$el.dataset.template.replace(':count', selected.length)" data-template="{{ __('hr_chat.ui.selected_count', ['count' => ':count']) }}"></p>
                    <x-button size="sm" :loading="false" x-on:click="forward(selected)" x-bind:disabled="! selected.length" data-testid="chat-select-forward">{{ __('hr_chat.ui.forward') }}</x-button>
                </div>

                @if ($searching)
                    <div x-on:keydown.escape.stop="$wire.closeSearch()" class="absolute inset-0 z-20 flex flex-col bg-surface-1" role="dialog" aria-modal="true" aria-label="{{ __('hr_chat.ui.search_in_chat') }}" data-testid="chat-search">
                        @include('hr::chat.partials.panel-header', ['title' => __('hr_chat.ui.search_in_chat'), 'back' => 'closeSearch'])
                        <div class="px-3 py-2">
                            <input type="search" wire:model.live.debounce.300ms="find" x-init="$el.focus({ preventScroll: true })"
                                   placeholder="{{ __('hr_chat.ui.search_messages') }}" aria-label="{{ __('hr_chat.ui.search_messages') }}"
                                   class="border border-line bg-surface-1 px-3 text-ink h-9 w-full rounded-full text-sm max-md:text-body" data-testid="chat-search-input">
                        </div>
                        <div class="min-h-0 flex-1 overflow-y-auto px-1 pb-2" data-csb-exclude>
                            @include('hr::chat.partials.found-messages', ['inChat' => true])
                            @if ($found->isEmpty() && mb_strlen(trim($find)) > 1)
                                <p class="px-6 py-10 text-center text-sm text-ink-muted">{{ __('hr_chat.ui.no_messages_found') }}</p>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($infoOpen)
                    <livewire:hr.chat.group-info :conversation-id="$conversationId" wire:key="chat-group-info-{{ $conversationId }}" />
                @endif

                @if ($canSend)
                    <form x-on:submit.prevent="submit()" x-show="! selecting" class="border-t border-line bg-surface-1 px-2 py-1.5"
                          data-upload-url="{{ route('hr.chat.messages.store', $conversationId) }}"
                          data-max-bytes="{{ (int) config('chat.max_file_kb') * 1024 }}"
                          data-max-files="{{ (int) config('chat.max_files_per_message') }}">
                        @error('draft')
                            <p class="mb-1 text-xs text-brand-text" role="alert">{{ $message }}</p>
                        @enderror

                        @include('hr::chat.partials.composer-bar')

                        {{-- Files chosen to send (before sending): Alpine's own list, so Livewire leaves it alone. --}}
                        <div wire:ignore>
                            <p x-show="uploadError" x-text="uploadError" x-cloak class="mb-1 text-xs text-brand-text" role="alert"></p>
                            <div x-show="files.length" x-cloak class="mb-1.5 flex flex-col gap-1" data-testid="chat-pending-files">
                                <template x-for="(item, index) in files" :key="item.key">
                                    <div class="flex items-center gap-2 rounded-lg bg-surface-2 px-2 py-1.5">
                                        <template x-if="item.preview">
                                            <img :src="item.preview" alt="" class="size-9 shrink-0 rounded object-cover">
                                        </template>
                                        <template x-if="! item.preview">
                                            <span class="grid size-9 shrink-0 place-items-center rounded bg-surface-1 text-ink-muted" aria-hidden="true">
                                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
                                            </span>
                                        </template>
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-xs font-semibold text-ink" dir="auto" x-text="item.name"></span>
                                            <span class="block text-xs text-ink-faint" x-text="item.sizeLabel"></span>
                                        </span>
                                        <x-button variant="ghost" size="sm" icon="x-mark" :loading="false" x-on:click="removeFile(index)" x-show="! uploading"
                                                  class="shrink-0" :aria-label="__('hr_chat.ui.remove_file')" :title="__('hr_chat.ui.remove_file')" />
                                    </div>
                                </template>
                                <div x-show="uploading" x-cloak class="h-1 overflow-hidden rounded-full bg-surface-2" role="progressbar"
                                     :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100" aria-label="{{ __('hr_chat.ui.uploading') }}">
                                    <div class="h-full bg-primary transition-[width]" :style="`width: ${progress}%`"></div>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-end gap-1.5">
                            <input type="file" multiple x-ref="fileInput" class="hidden" x-on:change="addFiles($event.target.files); $event.target.value = ''"
                                   data-testid="chat-file-input">
                            {{-- Editing changes the text only: no files then. --}}
                            <button type="button" x-on:click="$refs.fileInput.click()" x-bind:disabled="uploading" @if ($editing) hidden @endif
                                    class="grid [&[hidden]]:hidden size-9 md:size-[1.8rem] shrink-0 place-items-center rounded-full text-ink-muted hover:bg-surface-2 hover:text-ink disabled:opacity-50"
                                    aria-label="{{ __('hr_chat.ui.attach') }}" title="{{ __('hr_chat.ui.attach') }}" data-testid="chat-attach">
                                <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.4 11.6-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"/></svg>
                            </button>
                            <textarea x-ref="composer" wire:model="draft" x-on:keydown="keydown($event)" x-on:paste="pasted($event)"
                                      rows="1" dir="auto" maxlength="{{ config('chat.max_message_length') }}"
                                      x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 120) + 'px'"
                                      {{-- chat.js whispers "typing…" from here, with this name. --}}
                                      data-chat-composer="{{ $directory->nameOf(auth()->user()) }}"
                                      placeholder="{{ __('hr_chat.ui.type_message') }}" aria-label="{{ __('hr_chat.ui.type_message') }}"
                                      class="max-h-[120px] min-h-9 flex-1 resize-none rounded-[18px] border-0 bg-surface-2 font-composer px-3 py-2 text-sm md:min-h-[1.8rem] md:py-[0.275rem] text-ink max-md:text-body"
                                      data-testid="chat-composer"></textarea>
                            {{-- Phones only: a phone keyboard has no Shift+Enter, so Enter
                                 makes a new line there and this button sends. On desktop
                                 Enter sends (Shift+Enter is a new line). --}}
                            <button type="submit" wire:loading.attr="disabled" wire:target="send"
                                    class="grid size-9 shrink-0 place-items-center rounded-full bg-primary text-white disabled:opacity-60 md:hidden"
                                    aria-label="{{ __('hr_chat.ui.send') }}" title="{{ __('hr_chat.ui.send') }}" data-testid="chat-send">
                                <svg class="size-4 rtl:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4z"/><path d="M22 2 11 13"/></svg>
                            </button>
                        </div>
                    </form>
                @else
                    <p x-show="! selecting" class="border-t border-line bg-surface-1 px-3 py-2.5 text-center text-xs text-ink-faint">{{ __('hr_chat.ui.cannot_reply') }}</p>
                @endif
            </section>
        @endif
    @endif
</div>
