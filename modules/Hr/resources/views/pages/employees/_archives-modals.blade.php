{{--
    The archive page's modals: new folder, rename, share, delete. Included by ⚡archives.blade.php.
--}}
<x-ui.modal wire:model="showFolderModal" size="sm" :title="__('hr_employees.archives.new_folder')" submit="createFolder" close="closeFolderModal">
    @if ($showFolderModal)
        <x-ui.form-input wire:model="newFolderName" :label="__('hr_employees.archives.folder_name')" maxlength="255" required />
        {{-- Whose folder this creates: the mode decides where it lives and who sees it. --}}
        <p class="mt-2 text-sm text-secondary-medium dark:text-ink-muted" data-test="new-folder-whose">{{ $isShared ? __('hr_employees.archives.new_folder_shared') : __('hr_employees.archives.new_folder_mine') }}</p>
    @endif
</x-ui.modal>

<x-ui.modal wire:model="showRenameModal" size="sm" :title="__('hr_employees.archives.rename')" submit="saveRename" close="closeRename">
    @if ($showRenameModal)
        <x-ui.form-input wire:model="editingName" :label="__('hr_employees.archives.folder_name')" maxlength="255" required />
    @endif
</x-ui.modal>

<x-ui.modal wire:model="showShareModal" size="md" :title="__('hr_employees.archives.share')" submit="saveShare" close="closeShare">
    @if ($showShareModal)
        {{-- Every login (HrPickerScopes::ArchiveUsers), fetched when the menu opens. --}}
        <x-ui.form-select wire:model.live="shareWith" wire:key="archive-share-{{ $sharingId }}" picker-scope="hr.archive-users" :picker-parameters="['folder' => $sharingId]" :label="__('hr_employees.archives.shared_with')" multiple />
        @error('shareWith') <p class="mt-1 text-sm text-status-critical">{{ $message }}</p> @enderror

        {{-- Each person's role: a viewer opens, an editor also uploads, renames and shares. --}}
        @if ($this->sharePeople !== [])
            <ul class="mt-3 flex flex-col gap-2" data-test="share-people">
                @foreach ($this->sharePeople as $personId => $personName)
                    <li class="flex items-center justify-between gap-3 text-sm" wire:key="share-person-{{ $personId }}">
                        <span dir="auto" class="min-w-0 truncate">{{ $personName }}</span>
                        <select wire:model="shareRoles.{{ $personId }}" class="rounded-lg border border-panel-border bg-transparent px-2 py-1 text-sm" aria-label="{{ __('hr_employees.archives.role') }}">
                            @foreach (\Modules\Hr\Support\Employees\FolderAccess::SHARE_ROLES as $role)
                                <option value="{{ $role }}">{{ __('hr_employees.archives.roles.'.$role) }}</option>
                            @endforeach
                        </select>
                    </li>
                @endforeach
            </ul>
        @endif

        {{-- Groups, kept as groups: whoever is in one later has access too. --}}
        <fieldset class="mt-5 flex flex-col gap-2" data-test="share-groups">
            <legend class="text-sm font-semibold">{{ __('hr_employees.archives.groups') }}</legend>
            @foreach ($groupShares as $index => $share)
                <div class="flex items-center justify-between gap-3 text-sm" wire:key="share-group-{{ $share['type'] }}-{{ $share['id'] }}">
                    <span class="min-w-0 truncate"><span class="text-secondary-medium dark:text-ink-muted">{{ __('hr_employees.archives.group_types.'.$share['type']) }}:</span> <span dir="auto">{{ $share['label'] }}</span></span>
                    <span class="flex items-center gap-1">
                        <select wire:model="groupShares.{{ $index }}.role" class="rounded-lg border border-panel-border bg-transparent px-2 py-1 text-sm" aria-label="{{ __('hr_employees.archives.role') }}">
                            @foreach (\Modules\Hr\Support\Employees\FolderAccess::SHARE_ROLES as $role)
                                <option value="{{ $role }}">{{ __('hr_employees.archives.roles.'.$role) }}</option>
                            @endforeach
                        </select>
                        <x-ui.button tone="ghost" size="sm" icon="x-mark" wire:click="removeGroupShare({{ $index }})" :aria-label="__('hr_employees.archives.remove_group')" />
                    </span>
                </div>
            @endforeach
            <div class="flex flex-wrap items-end gap-2">
                <select wire:model.live="groupType" class="rounded-lg border border-panel-border bg-transparent px-2 py-1.5 text-sm" aria-label="{{ __('hr_employees.archives.group_type') }}" data-test="share-group-type">
                    <option value="">{{ __('hr_employees.archives.group_type') }}</option>
                    @foreach (\Modules\Hr\Support\Employees\FolderAccess::GROUP_TYPES as $type)
                        <option value="{{ $type }}">{{ __('hr_employees.archives.group_types.'.$type) }}</option>
                    @endforeach
                </select>
                @if ($groupType !== '')
                    <select wire:model="groupValue" class="min-w-40 rounded-lg border border-panel-border bg-transparent px-2 py-1.5 text-sm" aria-label="{{ __('hr_employees.archives.group') }}">
                        <option value="">{{ __('hr_employees.archives.group') }}</option>
                        @foreach ($this->groupOptions as $optionId => $optionName)
                            <option value="{{ $optionId }}">{{ $optionName }}</option>
                        @endforeach
                    </select>
                    <select wire:model="groupRole" class="rounded-lg border border-panel-border bg-transparent px-2 py-1.5 text-sm" aria-label="{{ __('hr_employees.archives.role') }}">
                        @foreach (\Modules\Hr\Support\Employees\FolderAccess::SHARE_ROLES as $role)
                            <option value="{{ $role }}">{{ __('hr_employees.archives.roles.'.$role) }}</option>
                        @endforeach
                    </select>
                    <x-ui.button tone="secondary" size="sm" icon="plus" wire:click="addGroupShare" data-test="share-add-group">{{ __('hr_employees.archives.add_group') }}</x-ui.button>
                @endif
            </div>
            @error('groupValue') <p class="text-sm text-status-critical">{{ $message }}</p> @enderror
        </fieldset>
    @endif
</x-ui.modal>

<x-ui.confirm-modal
    wire:model="showDeleteModal"
    close="cancelDelete"
    :title="$deleting === 'folder' ? __('hr_employees.archives.delete_folder_title') : __('hr_employees.archives.delete_file_title')"
    :message="$deleting === 'folder' ? __('hr_employees.archives.delete_folder_body') : __('hr_employees.archives.delete_file_body')"
    confirm="deleteConfirmed"
    :confirm-label="__('common.delete')"
    confirm-test="confirm-archive-delete"
/>
