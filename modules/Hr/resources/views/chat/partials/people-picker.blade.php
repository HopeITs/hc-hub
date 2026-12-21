{{-- Ticking colleagues for a group (Modules\Hr\Livewire\Chat\PicksPeople). Expects $people and $pickedPeople. --}}
<div class="px-3 py-2">
    @if ($pickedPeople->isNotEmpty())
        <ul class="mb-2 flex max-h-20 flex-wrap gap-1.5 overflow-y-auto" data-testid="chat-picked">
            @foreach ($pickedPeople as $person)
                <li wire:key="chat-picked-{{ $person['id'] }}" class="flex max-w-full items-center gap-1.5 rounded-full bg-surface-2 py-0.5 pe-2.5 ps-0.5 text-xs font-semibold text-ink">
                    <img src="{{ $person['avatar'] }}" alt="" class="size-5 rounded-full object-cover">
                    <span class="truncate">{{ $person['name'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
    <input type="search" wire:model.live.debounce.300ms="peopleSearch" x-init="$el.focus({ preventScroll: true })"
           placeholder="{{ __('hr_chat.ui.search_people') }}" aria-label="{{ __('hr_chat.ui.search_people') }}"
           class="border border-line bg-surface-1 px-3 text-ink h-9 w-full rounded-full text-sm max-md:text-body">
    @error('members')
        <p class="mt-1 text-sm text-brand-text" role="alert">{{ $message }}</p>
    @enderror
</div>
<div class="min-h-0 flex-1 overflow-y-auto px-1 pb-2" data-csb-exclude>
    @forelse ($people as $person)
        <label wire:key="chat-pick-{{ $person['id'] }}" class="flex cursor-pointer items-center gap-2.5 rounded-lg px-2 py-2 hover:bg-surface-2" data-testid="chat-pick">
            <img src="{{ $person['avatar'] }}" alt="" class="size-9 shrink-0 rounded-full object-cover">
            <span class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">{{ $person['name'] }}</span>
            <input type="checkbox" class="hr-check" wire:click="togglePerson({{ $person['id'] }})" @checked(in_array($person['id'], $picked, true))>
        </label>
    @empty
        <p class="px-6 py-10 text-center text-sm text-ink-muted">{{ __('hr_chat.ui.no_people') }}</p>
    @endforelse
</div>
