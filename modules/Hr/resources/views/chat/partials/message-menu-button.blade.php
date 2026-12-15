{{-- The ⋮ beside a message (desktop, on hover or keyboard focus): opens its menu. --}}
<x-button variant="ghost" size="sm" icon="ellipsis-vertical" :loading="false" x-on:click.stop="openMenu($event)"
          class="shrink-0 opacity-0 focus-visible:opacity-100 group-hover:opacity-100 max-md:hidden"
          :aria-label="__('hr_chat.ui.message_actions')" :title="__('hr_chat.ui.message_actions')" aria-haspopup="menu"
          data-testid="chat-message-menu" />
