{{-- One line of a chat menu (a message's, a chat's). Expects $action, its words and test id, and $item: when (Alpine, or null for always), do, icon. --}}
<button type="button" role="menuitem" x-on:click="{{ $item['do'] }}; menu = null" @if ($item['when']) x-show="{{ $item['when'] }}" @endif
        class="flex w-full items-center gap-2.5 px-3 py-2 text-start text-sm text-ink hover:bg-surface-2" data-testid="chat-menu-{{ $action }}">
    <svg @class(['size-4 shrink-0 text-ink-muted', 'rtl:-scale-x-100' => in_array($action, ['reply', 'forward'], true)]) viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $item['icon'] !!}</svg>
    {{ __('hr_chat.ui.'.$action) }}
</button>
