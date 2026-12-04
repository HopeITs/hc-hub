<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use App\Models\Permission;
use App\Support\EmployeeLookup;
use App\Support\EmployeeProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Who is who for media requests, read from hub data only:
 *
 *  - Media team        accounts holding media-requests.work
 *  - Media manager     accounts holding media-requests.manage
 *  - Program approver  the program's manager (programs.manager_id, an HR
 *                      employee), when their account holds media-requests.approve
 *  - Specialties       read from the HR position title (EmployeeProfile)
 *
 * Request columns hold HR employee ids while permissions sit on accounts, so
 * this class also bridges the two (employeeOf / userOf / usersByEmployeeId).
 * Only accounts with an active HR employee are on a roster. The rosters
 * (members, managers) leave out administrator roles, which hold every
 * permission: they may still act (isMember, canManage) but are never listed
 * or suggested. Results are memoized: the instance is scoped per request or
 * job in MediaRequestsServiceProvider; call flush() after a role or program
 * manager changes in the same request.
 */
final class MediaTeam
{
    public const string WorkPermission = 'media-requests.work';

    public const string ManagePermission = 'media-requests.manage';

    public const string ApprovePermission = 'media-requests.approve';

    /**
     * @var array<string, mixed>
     */
    private array $memo = [];

    public function __construct(private readonly EmployeeLookup $employees) {}

    /**
     * Whether the user may do the team's work (assigned, archive, open files).
     */
    public function isMember(?User $user): bool
    {
        return $user !== null && $user->can(self::WorkPermission);
    }

    /**
     * Whether the user sees a request's archive link: the team and whoever
     * manages it, never the requester.
     */
    public function seesArchive(?User $user): bool
    {
        return $this->isMember($user) || $this->canManage($user);
    }

    /**
     * Whether the user acts as the media manager: approves the media side,
     * assigns, checks results. Super Admin stands in (setup, absences).
     */
    public function canManage(?User $user): bool
    {
        return $user !== null && $user->can(self::ManagePermission);
    }

    /**
     * The media team (workers), by name.
     *
     * @return Collection<int, User>
     */
    public function members(): Collection
    {
        return $this->memo['members'] ??= $this->roster(self::WorkPermission);
    }

    /**
     * The media manager(s), by name.
     *
     * @return Collection<int, User>
     */
    public function managers(): Collection
    {
        return $this->memo['managers'] ??= $this->roster(self::ManagePermission);
    }

    /**
     * The account that approves requests for the program: its manager, when
     * active and holding media-requests.approve. Null for no program, a
     * program without a manager, or a manager who may not approve.
     */
    public function programApprover(?Program $program): ?User
    {
        $managerId = $program?->manager_id;

        return $managerId === null ? null : ($this->approversByEmployeeId()[(int) $managerId] ?? null);
    }

    /**
     * The programs the user approves requests for: the ones they manage, when
     * they hold media-requests.approve.
     *
     * @return list<int>
     */
    public function approvedProgramIds(?User $user): array
    {
        if ($user === null || ! $user->can(self::ApprovePermission)) {
            return [];
        }

        return $user->managedProgramIds();
    }

    public function approvesFor(?User $user, ?int $programId): bool
    {
        return $programId !== null && in_array($programId, $this->approvedProgramIds($user), true);
    }

    /**
     * The HR employee behind the account (a Modules\Hr Employee, typed as
     * Model so this module does not import HR), or null without one.
     */
    public function employeeOf(?User $user): ?Model
    {
        if ($user?->employee_id === null) {
            return null;
        }

        /** @var Model|null */
        return $user->loadMissing('employee')->getRelation('employee');
    }

    /**
     * The account of an HR employee, or null when they have none.
     */
    public function userOf(?int $employeeId): ?User
    {
        return $employeeId === null ? null : ($this->usersByEmployeeId([$employeeId])[$employeeId] ?? null);
    }

    /**
     * The accounts of several HR employees in one query, keyed by employee id;
     * employees without an account are left out.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, User>
     */
    public function usersByEmployeeId(array $employeeIds): array
    {
        /** @var array<int, User|null> $known */
        $known = $this->memo['users-by-employee'] ?? [];
        $missing = array_values(array_diff(array_unique($employeeIds), array_keys($known)));

        if ($missing !== []) {
            $found = User::query()->whereIn('employee_id', $missing)->get()->keyBy('employee_id');

            foreach ($missing as $employeeId) {
                $known[$employeeId] = $found->get($employeeId);
            }

            $this->memo['users-by-employee'] = $known;
        }

        $result = [];

        foreach ($employeeIds as $employeeId) {
            if (($known[$employeeId] ?? null) !== null) {
                $result[$employeeId] = $known[$employeeId];
            }
        }

        return $result;
    }

    /**
     * The field a request belongs to (design, photo, video, montage), from
     * its service code and type, or null when no field takes it.
     */
    public function specialty(?string $service, ?string $type): ?string
    {
        foreach ($this->config('specialties') as $key => $specialty) {
            $types = $specialty['for'][$service] ?? null;

            if ($types === '*' || (is_array($types) && in_array($type, $types, true))) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * The member's own fields, read from their HR position title (English
     * and Arabic). Parts marked "(on need)" are left out: see extraSkillsOf().
     *
     * @return list<string>
     */
    public function skillsOf(?User $user): array
    {
        return $this->matchSpecialties($this->titleParts($user, onNeed: false));
    }

    /**
     * The fields the member covers when needed: "Photographer (on need)".
     *
     * @return list<string>
     */
    public function extraSkillsOf(?User $user): array
    {
        return array_values(array_diff($this->matchSpecialties($this->titleParts($user, onNeed: true)), $this->skillsOf($user)));
    }

    /**
     * 0 the field is theirs, 1 they do it on need, 2 not theirs (or no field).
     */
    public function skillRank(?User $user, ?string $specialty): int
    {
        if ($specialty === null) {
            return 2;
        }

        if (in_array($specialty, $this->skillsOf($user), true)) {
            return 0;
        }

        return in_array($specialty, $this->extraSkillsOf($user), true) ? 1 : 2;
    }

    /**
     * The team for a field: its specialists first, then those who do it on
     * need, then everyone else, each group by name. For a shoot, the team of
     * the place comes first (see coverage).
     *
     * @return Collection<int, User>
     */
    public function membersFor(?string $specialty, ?MediaRequest $request = null): Collection
    {
        $area = $request !== null && $this->onSite($request) ? $this->areaTeams($request) : null;

        return $this->members()
            ->sortBy(fn (User $user): array => [
                $area === null ? 0 : $this->areaRank($user, $area),
                $this->skillRank($user, $specialty),
            ])
            ->values();
    }

    /**
     * Open requests in each member's hands (assigned up to delivery), keyed by
     * HR employee id, counted in one query. Members with none are absent.
     *
     * @return array<int, int>
     */
    public function openLoad(): array
    {
        return $this->memo['open-load'] ??= MediaRequest::query()
            ->whereNotNull('assignee_id')
            ->whereIn('status', MediaRequestStatus::values([
                MediaRequestStatus::Assigned, MediaRequestStatus::InProgress, MediaRequestStatus::InternalReview,
                MediaRequestStatus::RequesterReview, MediaRequestStatus::Production, MediaRequestStatus::Delivery,
            ]))
            ->selectRaw('assignee_id, count(*) as open_count')
            ->groupBy('assignee_id')
            ->pluck('open_count', 'assignee_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Who fits the request best: of the people whose field it is (for a shoot,
     * the team of the place), the one with the least work in hand; on a tie the
     * order of membersFor() decides. Media managers only when nobody else fits.
     * Null when nobody fits.
     */
    public function suggestedAssignee(MediaRequest $request): ?User
    {
        $specialty = $this->specialty($request->service, $request->type);
        $onSite = $this->onSite($request);
        $fits = $this->membersFor($specialty, $request)->filter(
            fn (User $user): bool => $onSite ? $this->coversArea($user, $request) : ($specialty === null || $this->skillRank($user, $specialty) === 0),
        );
        $fits = $fits->reject(fn (User $user): bool => $this->canManage($user))->whenEmpty(fn () => $fits);
        $load = $this->openLoad();

        return $fits->sortBy(fn (User $user): int => $load[(int) $user->employee_id] ?? 0)->first();
    }

    /**
     * A photo or video shoot: someone has to be there, so the team of the
     * place does it. Design and video editing are open to the whole team.
     */
    public function onSite(MediaRequest $request): bool
    {
        return in_array($request->type, config('media-requests.coverage.on_site.'.$request->service, []), true);
    }

    /**
     * The governorates (upper-case city slugs) whose team covers the
     * request's place, nearest first.
     *
     * @return list<string>
     */
    public function areaTeams(MediaRequest $request): array
    {
        $slug = $this->citySlug($request->city_id);

        if ($slug === null) {
            return [];
        }

        $servedBy = array_change_key_case(config('media-requests.coverage.served_by', []), CASE_UPPER);

        return array_values(array_map(strtoupper(...), $servedBy[$slug] ?? [$slug]));
    }

    /**
     * Covered through a service agreement (Al-Jazira), not by our own team.
     */
    public function underAgreement(MediaRequest $request): bool
    {
        $slug = $this->citySlug($request->city_id);

        return $this->onSite($request)
            && $slug !== null
            && in_array($slug, array_map(strtoupper(...), config('media-requests.coverage.agreement', [])), true);
    }

    /**
     * Whether the member's own team covers the request; anyone does for work
     * that is not a shoot.
     */
    public function coversArea(?User $user, MediaRequest $request): bool
    {
        return ! $this->onSite($request)
            || ($user !== null && $this->areaRank($user, $this->areaTeams($request)) < 99);
    }

    /**
     * Position of the member's governorate among the covering ones (0 is
     * nearest), 99 when it is not among them or they have no governorate.
     *
     * @param  list<string>  $area
     */
    private function areaRank(User $user, array $area): int
    {
        $slug = $this->citySlug($this->employeeOf($user)?->getAttribute('city_id'));
        $index = $slug === null ? false : array_search($slug, $area, true);

        return $index === false ? 99 : $index;
    }

    /**
     * The upper-case slug of a city, read once for every city.
     */
    private function citySlug(mixed $cityId): ?string
    {
        if ($cityId === null) {
            return null;
        }

        /** @var array<int, string> $slugs */
        $slugs = $this->memo['city-slugs'] ??= City::query()->pluck('slug', 'id')
            ->map(fn (mixed $slug): string => strtoupper(trim((string) $slug)))->all();

        return $slugs[(int) $cityId] ?? null;
    }

    /**
     * Forget what this request has read, after a role, permission or program
     * manager changed.
     */
    public function flush(): void
    {
        $this->memo = [];
    }

    /**
     * Accounts with an active employee holding the permission, administrator
     * roles left out, by name.
     *
     * @return Collection<int, User>
     */
    private function roster(string $permission): Collection
    {
        if (! $this->permissionExists($permission)) {
            return new Collection;
        }

        return User::permission($permission)
            ->whereIn('users.employee_id', $this->employees->activeIdsIn(null))
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', config('access-control.administrator_roles', [])))
            ->orderByName()
            ->get();
    }

    /**
     * Every account that may approve for a program it manages, keyed by employee id.
     *
     * @return array<int, User>
     */
    private function approversByEmployeeId(): array
    {
        if (array_key_exists('approvers', $this->memo)) {
            return $this->memo['approvers'];
        }

        $approvers = [];

        if ($this->permissionExists(self::ApprovePermission)) {
            $managerIds = Program::query()->whereNotNull('manager_id')->select('manager_id');

            foreach (User::permission(self::ApprovePermission)
                ->whereIn('users.employee_id', $managerIds)
                ->whereIn('users.employee_id', $this->employees->activeIdsIn(null))
                ->get() as $user) {
                $approvers[(int) $user->employee_id] = $user;
            }
        }

        return $this->memo['approvers'] = $approvers;
    }

    private function permissionExists(string $permission): bool
    {
        return $this->memo['permission:'.$permission] ??= Permission::query()->where('name', $permission)->exists();
    }

    /**
     * The parts of the user's HR position titles, either the main ones or
     * the "(on need)" ones.
     *
     * @return list<string>
     */
    private function titleParts(?User $user, bool $onNeed): array
    {
        $profile = $user?->employee_id === null ? null : EmployeeProfile::for((int) $user->employee_id);

        if ($profile === null) {
            return [];
        }

        $needed = '/\(?\s*(on\s*need|when\s*needed|if\s*needed|عند\s*الحاجة)\s*\)?/iu';
        $parts = [];

        foreach ([$profile['position_title_en'], $profile['position_title_ar']] as $title) {
            foreach (preg_split('/\s*[\/,،|]\s*/u', trim((string) $title), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if ((preg_match($needed, $part) === 1) === $onNeed) {
                    $parts[] = $part;
                }
            }
        }

        return $parts;
    }

    /**
     * The specialties whose title pattern matches any of the parts.
     *
     * @param  list<string>  $parts
     * @return list<string>
     */
    private function matchSpecialties(array $parts): array
    {
        $text = implode(' / ', $parts);

        if ($text === '') {
            return [];
        }

        $matched = [];

        foreach ($this->config('specialties') as $key => $specialty) {
            if (isset($specialty['title']) && preg_match('/'.$specialty['title'].'/iu', $text) === 1) {
                $matched[] = (string) $key;
            }
        }

        return $matched;
    }

    /**
     * @return array<string, array{icon?: string, for: array<string, '*'|list<string>>, title?: string}>
     */
    private function config(string $key): array
    {
        return config('media-requests.'.$key, []);
    }
}
