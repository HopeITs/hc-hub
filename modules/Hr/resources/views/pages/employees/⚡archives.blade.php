<?php

use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Employees\ManageArchive;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\FolderGroupShare;
use Modules\Hr\Models\JobLevel;
use Modules\Hr\Models\MailList;
use Modules\Hr\Support\Employees\FolderAccess;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Policies\PolicyFolder;

/*
 * Archive folders, the Google Drive way (FolderAccess): "My folders" (the
 * private ones I made) and "Shared with me" (shared with me by name or through
 * a group I am in, my own shared folders, and the Policies folder every
 * employee reads). A viewer opens, an editor uploads, renames and shares, only
 * the owner deletes.
 */
new #[Layout('layouts::desk'), Title('hr_employees.titles.archives')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public bool $isShared = false;

    #[Locked]
    public ?int $folderId = null;

    /** @var list<\Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $uploads = [];

    public bool $showFolderModal = false;

    public string $newFolderName = '';

    public bool $showRenameModal = false;

    #[Locked]
    public string $renaming = '';

    #[Locked]
    public ?int $renamingId = null;

    public string $editingName = '';

    public bool $showShareModal = false;

    #[Locked]
    public ?int $sharingId = null;

    /** @var list<string> */
    public array $shareWith = [];

    /** @var array<int|string, string> user id => role */
    public array $shareRoles = [];

    /** @var list<array{type: string, id: int, role: string, label: string}> */
    public array $groupShares = [];

    public string $groupType = '';

    public string $groupValue = '';

    public string $groupRole = FolderAccess::VIEWER;

    public bool $showDeleteModal = false;

    #[Locked]
    public string $deleting = '';

    #[Locked]
    public ?int $deletingId = null;

    #[Locked]
    public string $deletingName = '';

    public function mount(?Folder $folder = null): void
    {
        Gate::authorize('viewAny', Folder::class);

        $this->isShared = request()->routeIs('hr.archives.shared');

        if ($folder?->exists) {
            Gate::authorize('view', $folder);
            $this->folderId = $folder->id;
        }
    }

    #[Computed]
    public function current(): ?Folder
    {
        return $this->folderId === null ? null : Folder::query()->findOrFail($this->folderId);
    }

    /**
     * Inside a folder: the subfolders I may open. At the top: my own private
     * folders, or what is shared with me plus the Policies folder.
     *
     * @return Collection<int, Folder>
     */
    #[Computed]
    public function folders(): Collection
    {
        $user = Auth::user();
        $access = app(FolderAccess::class);
        $query = Folder::query()->withCount('users')->with('groupShares');

        if ($this->folderId !== null) {
            return $query->where('parent_id', $this->folderId)->orderBy('name')->get()
                ->filter(fn (Folder $folder): bool => $access->canView($user, $folder))
                ->values();
        }

        if (! $this->isShared) {
            return $query->whereNull('parent_id')->where('user_id', $user->id)->where('is_shared', false)->orderBy('name')->get();
        }

        $library = app(PolicyFolder::class)->library()->id;

        return $query
            ->when($user->isAdministrator(),
                fn (Builder $q) => $q->whereNull('parent_id')->where(fn (Builder $q) => $q->where('is_shared', true)->orWhereNull('user_id')->orWhere('user_id', '!=', $user->id)),
                fn (Builder $q) => $q->where(fn (Builder $q) => $q
                    ->whereIn('id', $access->sharedWith($user)->select('folders.id'))
                    ->orWhere(fn (Builder $own) => $own->whereNull('parent_id')->where('user_id', $user->id)->where('is_shared', true))
                    ->orWhere('id', $library)))
            ->orderByDesc('is_policy_library')->orderBy('name')->get();
    }

    /**
     * @return Collection<int, object>
     */
    #[Computed]
    public function files(): Collection
    {
        return $this->folderId === null ? collect() : HrMedia::for(HrMedia::FOLDER, $this->folderId, ManageArchive::COLLECTION);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    #[Computed]
    public function trail(): array
    {
        $trail = [];
        $folder = $this->current;

        while ($folder !== null && count($trail) < 20) {
            array_unshift($trail, ['id' => $folder->id, 'name' => $folder->name]);
            $folder = $folder->parent_id === null ? null : Folder::query()->select(['id', 'name', 'parent_id'])->find($folder->parent_id);
        }

        return $trail;
    }

    /**
     * The people picked in the share dialog, by name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function sharePeople(): array
    {
        return User::query()->whereKey(array_map('intval', $this->shareWith))->get(['id', 'email', 'employee_id'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => trim($user->name.' · '.$user->email, ' ·')])
            ->all();
    }

    /**
     * @return array<int, string> id => name of the groups of the type picked
     */
    #[Computed]
    public function groupOptions(): array
    {
        return in_array($this->groupType, FolderAccess::GROUP_TYPES, true) ? $this->groupOptionsFor($this->groupType) : [];
    }

    public function canManage(?Folder $folder): bool
    {
        $user = Auth::user();

        if ($folder === null) {
            return $user->can('create', Folder::class) && (! $this->isShared || $user->isAdministrator());
        }

        return $user->can('manage', $folder);
    }

    public function canDelete(Folder $folder): bool
    {
        return Auth::user()->can('delete', $folder);
    }

    public function openFolderModal(): void
    {
        abort_unless($this->canManage($this->current), 403);

        $this->resetValidation();
        $this->newFolderName = '';
        $this->showFolderModal = true;
    }

    public function closeFolderModal(): void
    {
        $this->showFolderModal = false;
    }

    public function createFolder(): void
    {
        abort_unless($this->canManage($this->current), 403);

        $folder = app(ManageArchive::class)->createFolder(Auth::user(), $this->newFolderName, $this->current, $this->isShared);

        $this->showFolderModal = false;
        unset($this->folders);
        Flux::toast(variant: 'success', text: __('hr_employees.archives.saved'));

        if (Auth::user()->can('share', $folder)) {
            $this->openShare($folder->id);
        }
    }

    public function updatedUploads(): void
    {
        $folder = $this->current;
        abort_unless($folder !== null && $this->canManage($folder), 403);

        $this->validate([
            'uploads' => ['array', 'max:20'],
            'uploads.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,docx,xlsx,pptx,txt'],
        ], [], ['uploads.*' => __('hr_employees.archives.files')]);

        app(ManageArchive::class)->upload(Auth::user(), $folder, $this->uploads);

        $this->uploads = [];
        unset($this->files);
        Flux::toast(variant: 'success', text: __(app(PolicyFolder::class)->contains($folder) ? 'hr_policies.added' : 'hr_employees.archives.uploaded'));
    }

    public function openRename(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['folder', 'file'], true), 404);

        $folder = $kind === 'folder' ? Folder::query()->findOrFail($id) : $this->current;
        abort_unless($folder !== null && $this->canManage($folder), 403);

        $this->resetValidation();
        $this->renaming = $kind;
        $this->renamingId = $id;
        $this->editingName = $kind === 'folder' ? $folder->name : (string) (HrMedia::find($id)?->name ?? '');
        $this->showRenameModal = true;
    }

    public function closeRename(): void
    {
        $this->showRenameModal = false;
        $this->renamingId = null;
    }

    public function saveRename(): void
    {
        $actions = app(ManageArchive::class);

        if ($this->renaming === 'folder') {
            $folder = Folder::query()->findOrFail((int) $this->renamingId);
            abort_unless($this->canManage($folder), 403);
            $actions->renameFolder(Auth::user(), $folder, $this->editingName);
            unset($this->folders);
        } else {
            abort_unless($this->current !== null && $this->canManage($this->current), 403);
            $actions->renameFile(Auth::user(), $this->current, (int) $this->renamingId, $this->editingName);
            unset($this->files);
        }

        $this->closeRename();
        Flux::toast(variant: 'success', text: __('hr_employees.archives.saved'));
    }

    public function openShare(int $folderId): void
    {
        $folder = Folder::query()->findOrFail($folderId);
        Gate::authorize('share', $folder);

        $people = $folder->users()->get(['users.id'])->reject(fn (User $user): bool => (int) $user->id === (int) $folder->user_id);
        $options = [];

        $this->resetValidation();
        $this->sharingId = $folder->id;
        $this->shareWith = $people->map(fn (User $user): string => (string) $user->id)->values()->all();
        $this->shareRoles = $people->mapWithKeys(fn (User $user): array => [(int) $user->id => (string) $user->pivot->role])->all();
        $this->groupShares = $folder->groupShares->map(function (FolderGroupShare $share) use (&$options): array {
            $options[$share->group_type] ??= $this->groupOptionsFor($share->group_type);

            return ['type' => $share->group_type, 'id' => (int) $share->group_id, 'role' => $share->role, 'label' => $options[$share->group_type][$share->group_id] ?? '#'.$share->group_id];
        })->values()->all();
        $this->reset('groupType', 'groupValue', 'groupRole');
        $this->showShareModal = true;
    }

    public function closeShare(): void
    {
        $this->showShareModal = false;
        $this->sharingId = null;
    }

    /** Adds the chosen group to the dialog's list; nothing is saved until Save. */
    public function addGroupShare(): void
    {
        $id = (int) $this->groupValue;
        $options = $this->groupOptions;

        if (! isset($options[$id])) {
            $this->addError('groupValue', __('hr_employees.archives.pick_group'));

            return;
        }

        $this->groupShares = collect($this->groupShares)
            ->reject(fn (array $share): bool => $share['type'] === $this->groupType && $share['id'] === $id)
            ->push(['type' => $this->groupType, 'id' => $id, 'role' => in_array($this->groupRole, FolderAccess::SHARE_ROLES, true) ? $this->groupRole : FolderAccess::VIEWER, 'label' => $options[$id]])
            ->values()->all();

        $this->reset('groupType', 'groupValue', 'groupRole');
        $this->resetErrorBag('groupValue');
    }

    public function removeGroupShare(int $index): void
    {
        unset($this->groupShares[$index]);
        $this->groupShares = array_values($this->groupShares);
    }

    public function saveShare(): void
    {
        $folder = Folder::query()->findOrFail((int) $this->sharingId);
        $people = collect($this->shareWith)->mapWithKeys(fn (mixed $id): array => [(int) $id => $this->shareRoles[(int) $id] ?? FolderAccess::VIEWER])->all();

        app(ManageArchive::class)->share(Auth::user(), $folder, $people, $this->groupShares);

        $this->closeShare();
        unset($this->folders);
        Flux::toast(variant: 'success', text: __('hr_employees.archives.shared_done'));
    }

    public function confirmDelete(string $kind, int $id): void
    {
        abort_unless(in_array($kind, ['folder', 'file'], true), 404);

        $folder = $kind === 'folder' ? Folder::query()->findOrFail($id) : $this->current;
        abort_unless($folder !== null && $this->canDelete($folder), 403);

        $this->deleting = $kind;
        $this->deletingId = $id;
        $this->deletingName = $kind === 'folder' ? $folder->name : (string) (HrMedia::find($id)?->name ?? '');
        $this->showDeleteModal = true;
    }

    public function cancelDelete(): void
    {
        $this->showDeleteModal = false;
        $this->deletingId = null;
    }

    public function deleteConfirmed(): void
    {
        $actions = app(ManageArchive::class);

        if ($this->deleting === 'folder') {
            $folder = Folder::query()->findOrFail((int) $this->deletingId);
            abort_unless($this->canDelete($folder), 403);
            $actions->deleteFolder(Auth::user(), $folder);
            unset($this->folders);
            Flux::toast(variant: 'success', text: __('hr_employees.archives.deleted'));
        } else {
            abort_unless($this->current !== null && $this->canDelete($this->current), 403);
            $actions->deleteFile(Auth::user(), $this->current, (int) $this->deletingId);
            unset($this->files);
            Flux::toast(variant: 'success', text: __('hr_employees.archives.file_deleted'));
        }

        $this->cancelDelete();
    }
    /**
     * @return array<int, string> id => name of every group of one type
     */
    private function groupOptionsFor(string $type): array
    {
        $groups = match ($type) {
            'department' => Department::query()->orderBy('name')->get(),
            'job_level' => JobLevel::query()->get(),
            'program' => Program::query()->get(),
            'center' => Center::query()->get(),
            'city' => City::query()->get(),
            'mail_list' => MailList::query()->orderBy('position')->orderBy('name')->get(),
            default => collect(),
        };

        return $groups->mapWithKeys(fn (object $group): array => [(int) $group->id => (string) ($group->name ?? $group->id)])->all();
    }
};
?>

@php
    $routeName = $isShared ? 'hr.archives.shared' : 'hr.archives.mine';
    $current = $this->current;
    $canManageHere = $this->canManage($current);
    $canDeleteHere = $current !== null && $this->canDelete($current);
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $title = $isShared ? __('hr_employees.archives.shared') : __('hr_employees.archives.mine');
@endphp

<section class="@container/directory flex flex-col gap-5" data-archives="{{ $isShared ? 'shared' : 'mine' }}">
    <x-ui.detail-header
        :back="$current === null ? null : route($routeName, ['folder' => $current->parent_id])"
        :breadcrumbs="array_merge(
            [['label' => $title, 'url' => $current === null ? null : route($routeName)]],
            array_map(fn (array $crumb): array => ['label' => $crumb['name'], 'url' => $crumb['id'] === $folderId ? null : route($routeName, ['folder' => $crumb['id']])], $this->trail),
        )"
        :title="$current?->name ?? $title"
    >
        <x-slot:meta>
            <a href="{{ route('hr.archives.mine') }}" wire:navigate @class(['font-semibold underline' => ! $isShared])>{{ __('hr_employees.archives.mine') }}</a>
            <a href="{{ route('hr.archives.shared') }}" wire:navigate @class(['font-semibold underline' => $isShared])>{{ __('hr_employees.archives.shared') }}</a>
        </x-slot:meta>
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                @if ($current !== null && $canManageHere)
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-panel-border px-3 py-2 text-sm font-semibold" data-test="archive-upload">
                        <flux:icon.arrow-up-tray class="size-4" />
                        {{ __('hr_employees.archives.upload') }}
                        <input type="file" multiple class="sr-only" wire:model="uploads" accept=".pdf,.jpg,.jpeg,.png,.docx,.xlsx,.pptx,.txt">
                    </label>
                @endif
                @if ($canManageHere)
                    <x-button variant="primary" icon="folder-plus" wire:click="openFolderModal" data-test="new-folder">{{ __('hr_employees.archives.new_folder') }}</x-button>
                @endif
            </div>
        </x-slot:actions>
    </x-ui.detail-header>

    @error('uploads') <p class="text-sm text-status-critical">{{ $message }}</p> @enderror
    @error('uploads.*') <p class="text-sm text-status-critical">{{ $message }}</p> @enderror
    <p wire:loading wire:target="uploads" class="text-sm {{ $muted }}">{{ __('hr_employees.archives.uploading') }}</p>

    @if ($current?->is_policy_library)
        <p class="rounded-lg border border-panel-border px-4 py-3 text-sm" data-test="policy-folder-banner">{{ __('hr_policies.folder_banner') }}</p>
    @endif

    @if ($this->folders->isEmpty() && $this->files->isEmpty())
        <x-center-empty-state icon="folder" :title="$current === null ? __('hr_employees.archives.empty_heading') : __('hr_employees.archives.empty_files')" :description="$current === null ? __('hr_employees.archives.empty_body') : __('hr_employees.archives.allowed')" />
    @else
        @include('hr::pages.employees._archives-list')
    @endif

    @include('hr::pages.employees._archives-modals')
</section>
