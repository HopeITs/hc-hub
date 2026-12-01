<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Policies;

use Modules\Core\Models\User;
use Modules\Hr\Models\Folder;
use Modules\Hr\Support\Employees\HrAccess;

/**
 * The one archive folder that holds the policies.
 *
 * Every signed-in employee reads it (and what is inside, at any depth); an HR
 * role or the super-admin holding employees.update owns it: upload, replace,
 * rename, delete. Its own sharing is not used and the folder itself is never
 * deleted. Each PDF, Word or text file in it is a policy (PolicySync).
 */
final class PolicyFolder
{
    /** @var list<string> file types read into a policy; any other file stays a plain file */
    public const READABLE = ['pdf', 'docx', 'txt'];

    /** The folder, made on first use. */
    public function library(): Folder
    {
        return Folder::query()->where('is_policy_library', true)->whereNull('parent_id')->first()
            ?? Folder::query()->forceCreate([
                'name' => __('hr_policies.folder_name', [], (string) config('app.locale')),
                'parent_id' => null,
                'user_id' => null,
                'is_shared' => true,
                'inherits_access' => true,
                'is_policy_library' => true,
            ]);
    }

    /** The folder or one inside it. */
    public function contains(?Folder $folder): bool
    {
        $seen = [];

        for ($current = $folder; $current !== null && ! isset($seen[$current->id]); $current = $this->parentOf($current)) {
            $seen[$current->id] = true;

            if ($current->is_policy_library) {
                return true;
            }
        }

        return false;
    }

    /** The parent, read without lazy loading (strict mode is on). */
    private function parentOf(Folder $folder): ?Folder
    {
        if ($folder->parent_id === null) {
            return null;
        }

        return $folder->loadMissing('parent')->parent;

    }

    public function isLibrary(?Folder $folder): bool
    {
        return (bool) $folder?->is_policy_library && $folder->parent_id === null;
    }

    /** Upload, replace, rename and delete policies; choose which are required. */
    public static function canManage(?User $user): bool
    {
        return $user !== null
            && $user->can('employees.update')
            && (HrAccess::isHr($user) || HrAccess::isSuperAdmin($user));
    }

    public static function isReadable(?string $extension): bool
    {
        return in_array(strtolower((string) $extension), self::READABLE, true);
    }
}
