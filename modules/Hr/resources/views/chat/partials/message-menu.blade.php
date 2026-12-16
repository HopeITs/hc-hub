{{--
    A message's menu, at the pointer (or under the ⋮ button), over the whole
    page; and the delete question, over this chat. What the menu offers comes
    from the message row's data-chat-menu (chat.js openMenu); the server checks
    every action again.
--}}
<template x-teleport="body">
    <div x-show="menu" x-cloak x-transition:enter="dk-menu-in" x-transition:enter-start="dk-menu-from" x-ref="menu" x-on:click.outside="menu = null" x-on:keydown.escape.window="menu = null"
         class="fixed z-[9700] w-44 overflow-hidden rounded-[10px] border border-line-strong bg-surface-1 py-1"
         :style="menu && `left: ${menu.left}; top: ${menu.top}; bottom: ${menu.bottom}`"
         role="menu" aria-label="{{ __('hr_chat.ui.message_actions') }}" data-testid="chat-menu">
        @foreach ([
            'reply' => ['when' => null, 'do' => '$wire.replyTo(menu.id)', 'icon' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>'],
            'forward' => ['when' => null, 'do' => 'forward([menu.id])', 'icon' => '<path d="m15 14 5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>'],
            'copy' => ['when' => 'menu?.copy', 'do' => 'copyText(menu.id)', 'icon' => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>'],
            'edit' => ['when' => 'menu?.edit', 'do' => '$wire.startEdit(menu.id)', 'icon' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>'],
            'select' => ['when' => null, 'do' => 'startSelecting(menu.id)', 'icon' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>'],
            'delete' => ['when' => null, 'do' => 'confirming = menu', 'icon' => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/>'],
        ] as $action => $item)
            @continue($action === 'reply' && ! $canSend)
            @include('hr::chat.partials.menu-item')
        @endforeach
    </div>
</template>

{{-- Delete: for me, or (one's own message, or with a group's "delete messages" right) for everyone, with no trace. --}}
<div x-show="confirming" x-cloak x-transition:enter="dk-menu-in" x-transition:enter-start="dk-fade-from" x-on:keydown.escape.window="confirming = null" x-on:click.self="confirming = null"
     class="absolute inset-0 z-20 flex items-center justify-center bg-black/45 p-3"
     role="alertdialog" aria-modal="true" aria-labelledby="chat-delete-title-{{ $conversationId }}" data-testid="chat-delete-dialog">
    <div class="w-full max-w-72 rounded-xl border border-line-strong bg-surface-1 p-4">
        <p id="chat-delete-title-{{ $conversationId }}" class="font-semibold text-ink">{{ __('hr_chat.ui.delete_title') }}</p>
        <p class="mt-1 text-sm text-ink-muted" x-show="confirming?.everyone">{{ __('hr_chat.ui.delete_hint') }}</p>
        <div class="mt-3 flex flex-col gap-2">
            <x-button :loading="false" size="sm" full x-show="confirming?.everyone" x-on:click="$wire.deleteForEveryone(confirming.id); confirming = null"
                      data-testid="chat-delete-everyone">{{ __('hr_chat.ui.delete_for_everyone') }}</x-button>
            <x-button :loading="false" variant="outline" size="sm" full x-on:click="$wire.deleteForMe(confirming.id); confirming = null"
                      data-testid="chat-delete-me">{{ __('hr_chat.ui.delete_for_me') }}</x-button>
            <x-button :loading="false" variant="quiet" size="sm" full x-on:click="confirming = null">{{ __('hr_chat.ui.cancel') }}</x-button>
        </div>
    </div>
</div>
