<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Employees;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\FolderGroupShare;
use Modules\Hr\Models\MailListMember;
use Modules\Hr\Support\Policies\PolicyFolder;

/**
 * Who may do what with an archive folder, the Google Drive way:
 *
 *  - owner (folders.user_id, or the owner of a parent it inherits from): everything, deleting included;
 *  - editor: opens, uploads, makes subfolders, renames and shares;
 *  - viewer: opens, previews, downloads.
 *
 * A folder is shared with people one by one (folder_user.role) or with a group
 * (folder_group_shares), kept as the group: who is in it now, through a running
 * contract or a mailing list, has access. A subfolder takes its parent's access
 * unless inherits_access is off. The best role wins; an administrator is owner
 * everywhere. The policy library folder is the exception: every employee views
 * it and HR holding employees.update owns it.
 *
 * The folder role is the most a person may do; the archives.* permissions are a
 * ceiling above it (FolderPolicy, the download route).
 */
final class FolderAccess
{
    public const VIEWER = 'viewer';

    public const EDITOR = 'editor';

    public const OWNER = 'owner';

    /** @var list<string> the roles a share may give */
    public const SHARE_ROLES = [self::VIEWER, self::EDITOR];

    /** @var list<string> */
    public const GROUP_TYPES = ['department', 'job_level', 'program', 'center', 'city', 'mail_list'];

    private const RANK = [self::VIEWER => 1, self::EDITOR => 2, self::OWNER => 3];

    /** @var array<int, array<string, list<int>>> groups per user id, for this request */
    private array $groups = [];

    public function __construct(private readonly PolicyFolder $policyFolder) {}

    public function role(User $user, Folder $folder): ?string
    {
        if ($user->isAdministrator()) {
            return self::OWNER;
        }

        if ($this->policyFolder->contains($folder)) {
            return PolicyFolder::canManage($user) ? self::OWNER : self::VIEWER;
        }

        $groups = $this->groupsOf($user);
        $best = null;
        $seen = [];

        // inherits_access is null on a model made in this request before it is re-read: the column's default, on.
        for ($current = $folder; $current !== null && ! isset($seen[$current->id]); $current = ($current->inherits_access ?? true) ? $current->loadMissing('parent')->parent : null) {
            $seen[$current->id] = true;

            if ((int) $current->user_id === (int) $user->id) {
                return self::OWNER;
            }

            $best = $this->better($best, $current->users()->whereKey($user->id)->first()?->pivot?->getAttribute('role'));

            foreach ($current->loadMissing('groupShares')->groupShares as $share) {
                if (in_array((int) $share->group_id, $groups[$share->group_type] ?? [], true)) {
                    $best = $this->better($best, $share->role);
                }
            }
        }

        return $best;
    }

    public function canView(User $user, Folder $folder): bool
    {
        return $this->role($user, $folder) !== null;
    }

    /** Upload, make a subfolder, rename, share. */
    public function canEdit(User $user, Folder $folder): bool
    {
        return $this->atLeast($this->role($user, $folder), self::EDITOR);
    }

    public function canDelete(User $user, Folder $folder): bool
    {
        return $this->role($user, $folder) === self::OWNER;
    }

    public function atLeast(?string $role, string $needed): bool
    {
        return $role !== null && self::RANK[$role] >= self::RANK[$needed];
    }

    /**
     * Folders shared with the user by name or through a group they are in now,
     * not their own: the top of "Shared with me".
     *
     * @return Builder<Folder>
     */
    public function sharedWith(User $user): Builder
    {
        $groups = $this->groupsOf($user);

        return Folder::query()
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->id))
            ->where(function (Builder $query) use ($user, $groups): void {
                $query->whereHas('users', fn (Builder $users) => $users->whereKey($user->id));

                foreach ($groups as $type => $ids) {
                    if ($ids !== []) {
                        $query->orWhereHas('groupShares', fn (Builder $shares) => $shares->where('group_type', $type)->whereIn('group_id', $ids));
                    }
                }
            });
    }

    /**
     * The people in a group now: a running contract on a position of that
     * department, job level, program, center or city, or a mailing list they are
     * on and not leaving. People who left are never in a group.
     *
     * @return Builder<User>
     */
    public function members(string $type, int $id): Builder
    {
        $users = User::query()->whereHas('employee', fn (Builder $employee) => $employee->where('is_active', true));

        if ($type === 'mail_list') {
            return $users->whereIn('email', MailListMember::query()
                ->where('mail_list_id', $id)
                ->where('status', '!=', MailListMember::LEAVING)
                ->select('email'));
        }

        return $users->whereHas('employee.contracts', fn (Builder $contracts) => $contracts->activeNow()
            ->whereHas('position', fn (Builder $position) => match ($type) {
                'department' => $position->where('department_id', $id),
                'job_level' => $position->where('job_level_id', $id),
                'program' => $position->where('program_id', $id),
                'center' => $position->where('center_id', $id),
                'city' => $position->inCity($id),
                default => $position->whereRaw('1 = 0'),
            }));
    }

    /**
     * @return array<string, list<int>> the groups the user is in now, by type
     */
    public function groupsOf(User $user): array
    {
        if (isset($this->groups[$user->id])) {
            return $this->groups[$user->id];
        }

        $groups = array_fill_keys(self::GROUP_TYPES, []);

        if ($user->employee_id !== null && ! $user->hasLostAccess()) {
            Contract::query()->activeNow()
                ->where('employee_id', $user->employee_id)
                ->with('position.center')
                ->get()
                ->each(function (Contract $contract) use (&$groups): void {
                    $position = $contract->position;

                    if ($position === null) {
                        return;
                    }

                    foreach (['department' => 'department_id', 'job_level' => 'job_level_id', 'program' => 'program_id', 'center' => 'center_id'] as $type => $column) {
                        if ($position->{$column}) {
                            $groups[$type][] = (int) $position->{$column};
                        }
                    }

                    $city = $position->city_id ?: $position->center?->city_id;

                    if ($city) {
                        $groups['city'][] = (int) $city;
                    }
                });

            if ($user->email) {
                $groups['mail_list'] = MailListMember::query()
                    ->where('email', $user->email)
                    ->where('status', '!=', MailListMember::LEAVING)
                    ->pluck('mail_list_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();
            }
        }

        return $this->groups[$user->id] = array_map(fn (array $ids): array => array_values(array_unique($ids)), $groups);
    }

    /** Whether the share's group currently includes the user. */
    public function inGroup(User $user, FolderGroupShare $share): bool
    {
        return in_array((int) $share->group_id, $this->groupsOf($user)[$share->group_type] ?? [], true);
    }

    private function better(?string $current, ?string $candidate): ?string
    {
        if (! isset(self::RANK[$candidate ?? ''])) {
            return $current;
        }

        return $current === null || self::RANK[$candidate] > self::RANK[$current] ? $candidate : $current;
    }
}
