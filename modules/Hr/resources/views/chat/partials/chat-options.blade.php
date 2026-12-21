{{--
    A chat's options (pin, mute, search in it), at the pointer or under its ⋮
    button, over the whole page. Opened by chat.js for any [data-chat-options]:
    a row of the chats list or an open chat's header, in the dock and on the
    full chat page. The dock does the work wherever it was opened from.
--}}
<template x-teleport="body">
    <div x-show="menu" x-cloak x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from" x-ref="options" x-on:click.outside="menu = null" x-on:keydown.escape.window="menu = null"
         class="fixed z-[9700] w-56 overflow-hidden rounded-[10px] border border-line-strong bg-surface-1 py-1"
         :style="menu && `left: ${menu.left}; top: ${menu.top}; bottom: ${menu.bottom}`"
         role="menu" aria-label="{{ __('hr_chat.ui.chat_options') }}" data-testid="chat-options-menu">
        @foreach ([
            'search_in_chat' => ['when' => 'menu?.search', 'do' => 'searchIn(menu.id)', 'icon' => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>'],
            'pin' => ['when' => 'menu && ! menu.pinned', 'do' => '$wire.pin(menu.id, true)', 'icon' => '<path d="M12 17v5M9 10.8a2 2 0 0 1-1.1 1.8l-1.8.9A2 2 0 0 0 5 15.2V17h14v-1.8a2 2 0 0 0-1.1-1.8l-1.8-.9a2 2 0 0 1-1.1-1.7V6h1a2 2 0 0 0 0-4H8a2 2 0 0 0 0 4h1z"/>'],
            'unpin' => ['when' => 'menu?.pinned', 'do' => '$wire.pin(menu.id, false)', 'icon' => '<path d="M12 17v5M9 10.8a2 2 0 0 1-1.1 1.8l-1.8.9A2 2 0 0 0 5 15.2V17h14v-1.8a2 2 0 0 0-1.1-1.8l-1.8-.9a2 2 0 0 1-1.1-1.7V6h1a2 2 0 0 0 0-4H8a2 2 0 0 0 0 4h1z"/><path d="m3 3 18 18"/>'],
            'mute_1h' => ['when' => 'menu && ! menu.muted', 'do' => "\$wire.mute(menu.id, '1h')", 'icon' => '<path d="M8.7 3A6 6 0 0 1 18 8c0 2.7.4 4.6.9 6M17 17H3s3-2 3-9a4.7 4.7 0 0 1 .3-1.7M10.3 21a1.9 1.9 0 0 0 3.4 0M2 2l20 20"/>'],
            'mute_8h' => ['when' => 'menu && ! menu.muted', 'do' => "\$wire.mute(menu.id, '8h')", 'icon' => '<path d="M8.7 3A6 6 0 0 1 18 8c0 2.7.4 4.6.9 6M17 17H3s3-2 3-9a4.7 4.7 0 0 1 .3-1.7M10.3 21a1.9 1.9 0 0 0 3.4 0M2 2l20 20"/>'],
            'mute_always' => ['when' => 'menu && ! menu.muted', 'do' => "\$wire.mute(menu.id, 'always')", 'icon' => '<path d="M8.7 3A6 6 0 0 1 18 8c0 2.7.4 4.6.9 6M17 17H3s3-2 3-9a4.7 4.7 0 0 1 .3-1.7M10.3 21a1.9 1.9 0 0 0 3.4 0M2 2l20 20"/>'],
            'unmute' => ['when' => 'menu?.muted', 'do' => "\$wire.mute(menu.id, 'off')", 'icon' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.9 1.9 0 0 0 3.4 0"/>'],
        ] as $action => $item)
            @include('hr::chat.partials.menu-item')
        @endforeach
    </div>
</template>
