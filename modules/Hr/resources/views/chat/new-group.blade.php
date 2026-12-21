{{-- A new group (Modules\Hr\Livewire\Chat\NewGroup): who is in it, then its name and photo. --}}
<div class="flex min-h-0 flex-1 flex-col" x-data="chatGroupPhoto" data-testid="chat-new-group">
    @if (! $naming)
        @include('hr::chat.partials.panel-header', ['title' => __('hr_chat.ui.add_members'), 'back' => '$parent.closeNewGroup'])
        @include('hr::chat.partials.people-picker')
        <footer class="border-t border-line p-3">
            <x-button size="sm" full :loading="false" wire:click="next" :disabled="$picked === []" data-testid="chat-group-next">{{ __('hr_chat.ui.next') }}</x-button>
        </footer>
    @else
        @include('hr::chat.partials.panel-header', ['title' => __('hr_chat.ui.new_group'), 'back' => 'previous'])
        <form x-on:submit.prevent="createGroup()" class="flex min-h-0 flex-1 flex-col">
            <div class="flex items-center gap-3 px-3 py-3">
                {{-- The photo is optional; it waits in the page until the group exists. --}}
                <div wire:ignore class="shrink-0">
                    <label class="relative grid size-14 cursor-pointer place-items-center overflow-hidden rounded-full bg-primary text-white" title="{{ __('hr_chat.ui.group_photo') }}">
                        <input type="file" accept="image/jpeg,image/png,image/gif,image/webp" class="sr-only" aria-label="{{ __('hr_chat.ui.group_photo') }}"
                               x-on:change="choose($event.target.files[0])" data-testid="chat-group-photo">
                        <svg x-show="! preview" class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13.5" r="3.5"/></svg>
                        <img x-show="preview" x-cloak :src="preview" alt="" class="absolute inset-0 size-full object-cover">
                    </label>
                </div>
                <input type="text" wire:model="title" dir="auto" maxlength="{{ (int) config('chat.max_group_title_length') }}" x-init="$el.focus({ preventScroll: true })"
                       placeholder="{{ __('hr_chat.ui.group_name') }}" aria-label="{{ __('hr_chat.ui.group_name') }}"
                       class="h-9 min-w-0 flex-1 rounded-lg border border-line bg-surface-1 px-3 text-sm text-ink max-md:text-body" data-testid="chat-group-title">
            </div>
            @error('title')
                <p class="px-3 pb-2 text-sm text-brand-text" role="alert">{{ $message }}</p>
            @enderror
            <p class="px-3 pb-1 text-xs text-ink-faint">{{ trans_choice('hr_chat.ui.members_and_you', $pickedPeople->count(), ['count' => $pickedPeople->count()]) }}</p>
            <ul class="min-h-0 flex-1 overflow-y-auto px-1" data-csb-exclude>
                @foreach ($pickedPeople as $person)
                    <li wire:key="chat-new-member-{{ $person['id'] }}" class="flex items-center gap-2.5 px-2 py-1.5">
                        <img src="{{ $person['avatar'] }}" alt="" class="size-8 shrink-0 rounded-full object-cover">
                        <span class="min-w-0 flex-1 truncate text-sm text-ink">{{ $person['name'] }}</span>
                    </li>
                @endforeach
            </ul>
            <footer class="border-t border-line p-3">
                <x-button type="submit" size="sm" full target="create" data-testid="chat-group-create">{{ __('hr_chat.ui.create_group') }}</x-button>
            </footer>
        </form>
    @endif
</div>
