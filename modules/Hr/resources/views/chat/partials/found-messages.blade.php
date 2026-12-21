{{-- Messages found by a search (ChatDirectory::foundMessages). Expects $found, and $inChat when searching one open chat. --}}
@foreach ($found as $hit)
    <button type="button" wire:key="chat-found-{{ $hit['id'] }}"
            @if ($inChat ?? false) x-on:click="$wire.closeSearch().then(() => window.dispatchEvent(new CustomEvent('chat-jump', { detail: { conversationId: {{ $hit['conversation_id'] }}, messageId: {{ $hit['id'] }} } })))" @else wire:click="openMessage({{ $hit['conversation_id'] }}, {{ $hit['id'] }})" @endif
            class="flex w-full items-center gap-2.5 rounded-lg px-2 py-2 text-start hover:bg-surface-2" data-testid="chat-found">
        <x-hr::chat.avatar :item="$hit['item']" size="size-9" />
        <span class="min-w-0 flex-1">
            <span class="flex items-center gap-2">
                <span class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ $hit['title'] }}</span>
                <span class="shrink-0 text-xs text-ink-faint">{{ \Modules\Hr\Support\ChatTime::listLabel($hit['at']) }}</span>
            </span>
            <span class="line-clamp-2 text-xs text-ink-muted">@if ($hit['prefix'])<bdi class="text-ink-faint">{{ $hit['prefix'] }}</bdi> @endif<bdi>{{ $hit['text'] }}</bdi></span>
        </span>
    </button>
@endforeach
