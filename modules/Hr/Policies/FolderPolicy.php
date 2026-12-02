<?php

declare(strict_types=1);

namespace Modules\Hr\Policies;

use Modules\Core\Models\User;
use Modules\Hr\Models\Folder;
use Modules\Hr\Support\Employees\FolderAccess;
use Modules\Hr\Support\Policies\PolicyFolder;

/**
 * Archive folders, the Google Drive way (FolderAccess): a viewer opens one, an
 * editor manages it (uploads, subfolders, renames), only its owner deletes.
 * The archives.* permissions are a ceiling above the folder role. The policy
 * library folder is never shared: every employee already reads it.
 */
class FolderPolicy
{
    public function __construct(private readonly FolderAccess $access, private readonly PolicyFolder $policyFolder) {}

    public function viewAny(User $user): bool
    {
        return $user->can('archives.view');
    }

    public function view(User $user, Folder $folder): bool
    {
        return $user->can('archives.view') && $this->access->canView($user, $folder);
    }

    public function create(User $user): bool
    {
        return $user->can('archives.create');
    }

    public function manage(User $user, Folder $folder): bool
    {
        return $this->access->canEdit($user, $folder);
    }

    public function delete(User $user, Folder $folder): bool
    {
        return $this->access->canDelete($user, $folder);
    }

    public function share(User $user, Folder $folder): bool
    {
        return $user->can('archives.share')
            && $this->access->canEdit($user, $folder)
            && ! $this->policyFolder->contains($folder);
    }
}
