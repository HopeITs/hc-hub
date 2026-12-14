{{--
    "Message": opens a private chat with this person as a tab of the chat dock,
    from wherever they are shown (the person card, lists, the org chart).

      <x-hr::chat.message-button :employee-id="$id" :name="$name" />

    variant: button (outline button with words) | row (a contact line, as in
    the person card) | icon (a round icon).

    Drawn only when the chat is on, the person can receive messages (active,
    with an account) and is not the viewer. The click is handled by
    resources/js/chat.js (data-chat-with → 'chat-start' →
    Chat\Dock::startWithEmployee), which checks the same rules again.
--}}
@props(['employeeId', 'name' => '', 'variant' => 'button'])

@php
    $employeeId = (int) $employeeId;
    $shown = \Modules\Hr\Support\Chat\ChatDirectory::canMessage(auth()->user(), $employeeId);
    $named = __('hr_chat.ui.message_person_named', ['name' => $name]);
@endphp

@if ($shown)
    @switch($variant)
        @case('row')
            <button type="button" data-chat-with="{{ $employeeId }}" data-test="chat-message-button" aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'flex w-full items-center gap-2 rounded-lg border border-secondary-soft px-3 py-2 text-start font-medium transition hover:bg-secondary-soft/40 dark:border-line']) }}>
                <flux:icon.chat-bubble-left-right variant="outline" class="size-5 shrink-0" />
                <span class="truncate">{{ __('hr_chat.ui.message_in_chat') }}</span>
            </button>
            @break
        @case('icon')
            <button type="button" data-chat-with="{{ $employeeId }}" data-test="chat-message-button" title="{{ $named }}" aria-label="{{ $named }}"
                    {{ $attributes->merge(['class' => 'inline-flex size-11 shrink-0 items-center justify-center rounded-full transition hover:bg-secondary-soft/40']) }}>
                <flux:icon.chat-bubble-left-right variant="outline" class="size-5" />
            </button>
            @break
        @default
            <x-button variant="ghost" size="sm" :loading="false" icon="chat-bubble-left-right" data-chat-with="{{ $employeeId }}" data-test="chat-message-button"
                      :title="$named" :aria-label="$named" {{ $attributes }}>{{ __('hr_chat.ui.message_person') }}</x-button>
    @endswitch
@endif
