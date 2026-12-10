<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Employees;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\User;
use Modules\Hr\Http\Controllers\Employees\ArchiveFileController;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\FolderGroupShare;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\FolderAccess;
use Modules\Hr\Support\Employees\HrMedia;
use Modules\Hr\Support\Policies\PolicyFolder;
use Modules\Hr\Support\Policies\PolicySync;

/**
 * The writes of the archive folders (the old ArchivedFilesModule), the Google
 * Drive way (FolderAccess): an editor uploads, makes subfolders, renames and
 * shares; only the owner deletes. A subfolder takes its parent's access, so
 * nothing is copied onto it. Files are pdf / jpg / png / docx / xlsx / pptx /
 * txt up to 10 MB. Every file change in the policy library folder is passed on
 * to PolicySync, so the policies follow the folder.
 */
class ManageArchive
{
    public const COLLECTION = 'archived_files';

    public function __construct(
        private readonly FolderAccess $access,
        private readonly PolicyFolder $policyFolder,
        private readonly PolicySync $policySync,
    ) {}

    public function createFolder(User $actor, string $name, ?Folder $parent, bool $shared): Folder
    {
        Gate::forUser($actor)->authorize('create', Folder::class);

        if ($parent !== null) {
            Gate::forUser($actor)->authorize('manage', $parent);
        }

        $name = $this->validName($name, 'newFolderName');

        $folder = new Folder;
        $folder->forceFill(['name' => $name, 'parent_id' => $parent?->id, 'user_id' => $actor->id, 'is_shared' => $shared])->save();

        return $folder;
    }

    public function renameFolder(User $actor, Folder $folder, string $name): void
    {
        Gate::forUser($actor)->authorize('manage', $folder);
        abort_if($this->policyFolder->isLibrary($folder), 403);

        $folder->forceFill(['name' => $this->validName($name, 'editingName')])->save();
    }

    /**
     * Share a folder with people, each with a role, and with groups, kept as
     * groups. The owner is never a share. An id that is not a login is
     * refused, not silently dropped. Who was just given access is told.
     *
     * @param  array<int, string>  $people  user id => role
     * @param  list<array{type?: string, id?: int, role?: string}>  $groups
     *
     * @throws ValidationException
     */
    public function share(User $actor, Folder $folder, array $people, array $groups = []): void
    {
        Gate::forUser($actor)->authorize('share', $folder);

        $owner = (int) $folder->user_id;
        $wantedPeople = collect($people)
            ->mapWithKeys(fn (mixed $role, mixed $id): array => [(int) $id => $this->shareRole($role)])
            ->reject(fn (string $role, int $id): bool => $id === $owner);

        $known = User::query()->whereIn('id', $wantedPeople->keys())->pluck('id')->map(fn (mixed $id): int => (int) $id);

        if ($wantedPeople->keys()->diff($known)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'shareWith' => __('validation.exists', ['attribute' => __('hr_employees.archives.shared_with')]),
            ]);
        }

        $wantedGroups = collect($groups)
            ->map(fn (array $group): array => [
                'type' => (string) ($group['type'] ?? ''),
                'id' => (int) ($group['id'] ?? 0),
                'role' => $group['role'] ?? null,
            ])
            ->filter(fn (array $group): bool => in_array($group['type'], FolderAccess::GROUP_TYPES, true) && $group['id'] > 0)
            ->keyBy(fn (array $group): string => $group['type'].':'.$group['id']);

        $told = DB::transaction(function () use ($actor, $folder, $wantedPeople, $wantedGroups): Collection {
            $before = $folder->users()->pluck('users.id')->map(fn (mixed $id): int => (int) $id);

            $folder->users()->sync($wantedPeople->map(fn (string $role): array => ['role' => $role])->all());

            $existing = $folder->groupShares()->get()->keyBy(fn (FolderGroupShare $share): string => $share->group_type.':'.$share->group_id);
            $existing->except($wantedGroups->keys()->all())->each->delete();

            $told = $wantedPeople->keys()->diff($before);

            foreach ($wantedGroups as $key => $group) {
                FolderGroupShare::query()->updateOrCreate(
                    ['folder_id' => $folder->id, 'group_type' => $group['type'], 'group_id' => $group['id']],
                    ['role' => $this->shareRole($group['role']), 'shared_by_user_id' => $existing->get($key)->shared_by_user_id ?? $actor->id],
                );

                if (! $existing->has($key)) {
                    $told = $told->merge($this->access->members($group['type'], $group['id'])->pluck('users.id'));
                }
            }

            return $told;
        });

        $told = $told->map(fn (mixed $id): int => (int) $id)->unique()
            ->reject(fn (int $id): bool => in_array($id, [$owner, (int) $actor->id], true))
            ->values();

        if ($told->isNotEmpty()) {
            // HR notified the people added (FolderShared); the hub's
            // notification for it is not wired yet.
            event('hr.folder.shared', [$folder->id, $told->all(), $actor->id]);
        }
    }

    /**
     * Delete a folder, its sub-folders and every file in them. The policy
     * library folder itself is never deleted.
     */
    public function deleteFolder(User $actor, Folder $folder): void
    {
        Gate::forUser($actor)->authorize('delete', $folder);
        abort_if($this->policyFolder->isLibrary($folder), 403);

        $ids = [$folder->id];
        $frontier = [$folder->id];

        while ($frontier !== [] && count($ids) < 5000) {
            $frontier = Folder::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $ids = [...$ids, ...$frontier];
        }

        HrMedia::for(HrMedia::FOLDER, array_values($ids), self::COLLECTION)->each(function (object $media): void {
            $this->policySync->deleted((int) $media->id);
            HrMedia::delete((int) $media->id);
        });

        DB::transaction(function () use ($ids): void {
            DB::table('folder_user')->whereIn('folder_id', $ids)->delete();
            FolderGroupShare::query()->whereIn('folder_id', $ids)->delete();
            Folder::query()->whereIn('id', array_reverse($ids))->orderByDesc('id')->get()->each->delete();
        });
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    public function upload(User $actor, Folder $folder, array $files): int
    {
        Gate::forUser($actor)->authorize('manage', $folder);

        $this->throttle($actor);

        $stored = 0;

        foreach ($files as $file) {
            $id = HrMedia::store($this->allowed($file), HrMedia::FOLDER, $folder->id, self::COLLECTION, ['validated_upload' => true]);
            $this->policySync->added((int) $id);
            $stored++;
        }

        return $stored;
    }

    /**
     * A new version of a policy: the new file takes over the policy, its
     * settings and its agreements; the old file goes.
     */
    public function replacePolicyFile(User $actor, Folder $folder, int $mediaId, UploadedFile $file): void
    {
        abort_unless(PolicyFolder::canManage($actor) && $this->policyFolder->contains($folder), 403);
        $this->ownedFile($folder, $mediaId);

        $document = PolicyDocument::query()->where('media_id', $mediaId)->firstOrFail();

        if (! PolicyFolder::isReadable(strtolower($file->getClientOriginalExtension()))) {
            throw ValidationException::withMessages(['replacement' => __('hr_policies.replace_types')]);
        }

        $this->throttle($actor);

        $id = HrMedia::store($this->allowed($file), HrMedia::FOLDER, $folder->id, self::COLLECTION, ['validated_upload' => true]);

        $this->policySync->replace($document, (int) $id);
    }

    public function renameFile(User $actor, Folder $folder, int $mediaId, string $name): void
    {
        Gate::forUser($actor)->authorize('manage', $folder);
        $this->ownedFile($folder, $mediaId);

        HrMedia::updateProperties($mediaId, [], $this->validName($name, 'editingName'));
        $this->policySync->renamed($mediaId);
    }

    public function deleteFile(User $actor, Folder $folder, int $mediaId): void
    {
        Gate::forUser($actor)->authorize('delete', $folder);
        $this->ownedFile($folder, $mediaId);

        $this->policySync->deleted($mediaId);
        HrMedia::delete($mediaId);
    }

    private function throttle(User $actor): void
    {
        $key = 'archive-upload:'.$actor->id;

        if (RateLimiter::tooManyAttempts($key, 30)) {
            throw ValidationException::withMessages(['uploads' => __('hr_employees.archives.too_many')]);
        }

        RateLimiter::hit($key, 60);
    }

    private function allowed(UploadedFile $file): UploadedFile
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, ArchiveFileController::ALLOWED_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['uploads' => __('hr_employees.archives.allowed')]);
        }

        if ($extension === 'txt') {
            $contents = (string) file_get_contents($file->getRealPath());

            if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
                throw ValidationException::withMessages(['uploads' => __('hr_employees.archives.allowed')]);
            }
        }

        return $file;
    }

    private function shareRole(mixed $role): string
    {
        return in_array($role, FolderAccess::SHARE_ROLES, true) ? $role : FolderAccess::VIEWER;
    }

    private function ownedFile(Folder $folder, int $mediaId): void
    {
        $media = HrMedia::find($mediaId);

        abort_if($media === null || $media->model_type !== HrMedia::FOLDER || (int) $media->model_id !== $folder->id, 404);
    }

    private function validName(string $name, string $key): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw ValidationException::withMessages([$key => __('validation.required', ['attribute' => __('hr_employees.archives.folder_name')])]);
        }

        return $name;
    }
}
