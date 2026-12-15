{{--
    A group's info over its chat (Modules\Hr\Livewire\Chat\GroupInfo): name and
    photo, members, adding people, and one member's rights as an admin.
--}}
<div x-data="chatGroupPhoto" x-on:keydown.escape.stop="$wire.asking ? $wire.cancelAsking() : ($wire.screen === 'info' ? $wire.$parent.hideInfo() : $wire.back())"
     class="absolute inset-0 z-20 flex flex-col bg-surface-1" role="dialog" aria-modal="true" aria-label="{{ __('hr_chat.ui.group_info') }}" data-testid="chat-group-info">
    @if ($group)
        @if ($screen === 'add')
            @include('hr::chat.partials.panel-header', ['title' => __('hr_chat.ui.add_members'), 'back' => 'back'])
        @elseif ($member)
            @include('hr::chat.partials.panel-header', ['title' => $member['role'] === 'admin' ? __('hr_chat.ui.admin_rights') : __('hr_chat.ui.role_member'), 'back' => 'back'])
        @else
            @include('hr::chat.partials.panel-header', ['title' => __('hr_chat.ui.group_info'), 'back' => '$parent.hideInfo'])
        @endif

        @error('group')
            <p class="px-3 pt-2 text-sm text-brand-text" role="alert">{{ $message }}</p>
        @enderror

        @if ($screen === 'add')
            @include('hr::chat.partials.people-picker')
            <footer class="border-t border-line p-3">
                <x-button size="sm" full wire:click="addPicked" :disabled="$picked === []" data-testid="chat-add-picked">{{ __('hr_chat.ui.add') }}</x-button>
            </footer>
        @elseif ($member)
            <div class="min-h-0 flex-1 overflow-y-auto px-3 py-3" data-csb-exclude>
                <div class="flex items-center gap-2.5">
                    <x-hr::chat.avatar :item="$member['avatar']" size="size-10" />
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-ink">{{ $member['name'] }}</p>
                        <p class="truncate text-xs text-ink-faint">{{ $member['promoted_by'] ? __('hr_chat.ui.promoted_by', ['name' => $member['promoted_by']]) : __('hr_chat.ui.role_'.$member['role']) }}</p>
                    </div>
                </div>

                @if (in_array('admin', $member['can'], true))
                    <form wire:submit="saveAdmin" class="mt-4">
                        <fieldset>
                            <legend class="pb-1 text-xs font-semibold text-ink-faint">{{ __('hr_chat.ui.rights_title') }}</legend>
                            @foreach (\Modules\Hr\Models\ChatParticipant::RIGHTS as $right)
                                @php
                                    $held = $mine->hasRight($right);
                                @endphp
                                {{-- Nobody hands out a right they do not have. --}}
                                <label wire:key="chat-right-{{ $right }}" @class(['flex items-center gap-2.5 py-1.5 text-sm text-ink', 'cursor-pointer' => $held, 'opacity-50' => ! $held])>
                                    <span class="min-w-0 flex-1">{{ __('hr_chat.rights.'.$right) }}</span>
                                    <input type="checkbox" class="hr-check" wire:model="rights.{{ $right }}" @disabled(! $held)>
                                </label>
                            @endforeach
                        </fieldset>
                        <p class="mt-1 text-xs leading-relaxed text-ink-faint">{{ __('hr_chat.ui.rights_hint') }}</p>
                        <x-button type="submit" size="sm" full target="saveAdmin" class="mt-3" data-testid="chat-save-admin">{{ $member['role'] === 'admin' ? __('hr_chat.ui.save') : __('hr_chat.ui.make_admin') }}</x-button>
                    </form>
                    @if ($member['role'] === 'admin')
                        <x-button variant="outline" size="sm" full wire:click="dismissAdmin" class="mt-2" data-testid="chat-dismiss-admin">{{ __('hr_chat.ui.dismiss_admin') }}</x-button>
                    @endif
                @endif
                @if (in_array('remove', $member['can'], true))
                    <x-button variant="danger" size="sm" full :loading="false" wire:click="ask('remove')" class="mt-2" data-testid="chat-remove-member">{{ __('hr_chat.ui.remove_member') }}</x-button>
                @endif
            </div>
        @else
            <div class="min-h-0 flex-1 overflow-y-auto pb-2" data-csb-exclude>
                {{-- A refused photo; gone once another screen opens. --}}
                <p wire:key="chat-photo-error" x-init="error = ''" x-show="error" x-text="error" x-cloak class="px-3 pt-2 text-sm text-brand-text" role="alert"></p>
                <div class="flex flex-col items-center gap-2 px-3 py-4 text-center">
                    <x-hr::chat.avatar :item="['type' => 'group', 'avatar' => $photo]" size="size-16" />
                    @if ($renaming)
                        <form wire:submit="rename" class="flex w-full items-center gap-2">
                            <input type="text" wire:model="title" dir="auto" maxlength="{{ (int) config('chat.max_group_title_length') }}" x-init="$el.focus({ preventScroll: true })"
                                   aria-label="{{ __('hr_chat.ui.group_name') }}" class="h-9 min-w-0 flex-1 rounded-lg border border-line bg-surface-1 px-3 text-sm text-ink max-md:text-body" data-testid="chat-rename-input">
                            <x-button type="submit" size="sm" target="rename" data-testid="chat-rename-save">{{ __('hr_chat.ui.save') }}</x-button>
                        </form>
                    @else
                        <p class="max-w-full break-words text-sm font-semibold text-ink" dir="auto">{{ $group->title }}</p>
                    @endif
                    <p class="text-xs text-ink-faint">{{ trans_choice('hr_chat.ui.members', $members->count(), ['count' => $members->count()]) }}</p>

                    @if ($mine->hasRight('can_change_info') && ! $renaming)
                        <div class="flex items-center gap-2">
                            <x-button variant="ghost" size="sm" icon="pencil" :loading="false" wire:click="startRenaming" :aria-label="__('hr_chat.ui.rename_group')" :title="__('hr_chat.ui.rename_group')" data-testid="chat-rename" />
                            <input type="file" accept="image/jpeg,image/png,image/gif,image/webp" class="hidden" x-ref="photo" x-on:change="replace({{ $conversationId }}, $event.target.files[0]); $event.target.value = ''" data-testid="chat-group-photo">
                            <x-button variant="ghost" size="sm" icon="photo" :loading="false" x-on:click="$refs.photo.click()" x-bind:disabled="busy" :aria-label="__('hr_chat.ui.change_photo')" :title="__('hr_chat.ui.change_photo')" data-testid="chat-change-photo" />
                            @if ($photo)
                                <x-button variant="ghost" size="sm" icon="trash" wire:click="removePhoto" :aria-label="__('hr_chat.ui.remove_photo')" :title="__('hr_chat.ui.remove_photo')" data-testid="chat-remove-photo" />
                            @endif
                        </div>
                    @endif
                </div>

                @if ($mine->hasRight('can_add_members'))
                    <div class="px-3 pb-2">
                        <x-button variant="outline" size="sm" full :loading="false" wire:click="showAdd" data-testid="chat-add-members">{{ __('hr_chat.ui.add_members') }}</x-button>
                    </div>
                @endif

                <ul class="px-1" aria-label="{{ __('hr_chat.ui.members_title') }}">
                    @foreach ($members as $row)
                        <li wire:key="chat-member-{{ $row['id'] }}" @class(['relative flex items-center gap-2.5 rounded-lg px-2 py-1.5', 'hover:bg-surface-2' => $row['can'] !== []]) data-testid="chat-member">
                            <x-hr::chat.avatar :item="$row['avatar']" size="size-9" />
                            <span class="min-w-0 flex-1 truncate text-sm font-semibold text-ink">
                                @if ($row['can'] !== [])
                                    {{-- The whole row opens the member. --}}
                                    <button type="button" wire:click="openMember({{ $row['id'] }})" class="max-w-full truncate after:absolute after:inset-0 after:rounded-lg">{{ $row['name'] }}</button>
                                @else
                                    {{ $row['name'] }}
                                @endif
                                @if ($row['is_me'])<span class="font-normal text-ink-faint">({{ __('hr_chat.ui.you') }})</span>@endif
                            </span>
                            @if ($row['role'] !== 'member')
                                <span @class(['shrink-0 text-xs', 'text-brand-text' => $row['role'] === 'owner', 'text-ink-muted' => $row['role'] === 'admin'])>{{ __('hr_chat.ui.role_'.$row['role']) }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
            <footer class="border-t border-line p-3">
                <x-button variant="danger" size="sm" full :loading="false" wire:click="ask('leave')" data-testid="chat-leave">{{ __('hr_chat.ui.leave_group') }}</x-button>
            </footer>
        @endif

        @if ($asking)
            <div wire:click.self="cancelAsking" class="absolute inset-0 z-10 flex items-center justify-center bg-black/45 p-3" role="alertdialog" aria-modal="true" aria-labelledby="chat-ask-{{ $conversationId }}" data-testid="chat-ask">
                <div class="w-full max-w-72 rounded-xl border border-line-strong bg-surface-1 p-4">
                    <p id="chat-ask-{{ $conversationId }}" class="font-semibold text-ink">{{ $asking === 'leave' ? __('hr_chat.ui.leave_title') : __('hr_chat.ui.remove_title', ['name' => $member['name'] ?? '']) }}</p>
                    @if ($asking === 'leave' && $mine->isOwner() && $members->count() > 1)
                        <p class="mt-1 text-sm text-ink-muted">{{ __('hr_chat.ui.leave_owner_hint') }}</p>
                    @endif
                    <div class="mt-3 flex flex-col gap-2">
                        <x-button size="sm" full wire:click="{{ $asking === 'leave' ? 'leave' : 'removeMember' }}" data-testid="chat-ask-confirm">{{ $asking === 'leave' ? __('hr_chat.ui.leave_group') : __('hr_chat.ui.remove_member') }}</x-button>
                        <x-button variant="quiet" size="sm" full :loading="false" wire:click="cancelAsking">{{ __('hr_chat.ui.cancel') }}</x-button>
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>
