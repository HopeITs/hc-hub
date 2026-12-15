<?php

declare(strict_types=1);

namespace Modules\Tracking\Policies;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ProposalLocation;

/**
 * A center's team (roadmap 2.2, D4); the center is a proposal location
 * row (Y-18). Whoever may see the center sees its
 * team; whoever manages the center (proposals.manage-centers holders, its responsible and
 * its program's manager, see ProposalLocationPolicy::update()) adds and ends members.
 * A member is not given anything by being on the team.
 */
class ProjectMemberPolicy
{
    /**
     * Determine whether the user can see the project's team.
     */
    public function viewAny(User $user, ProposalLocation $project): bool
    {
        return Gate::forUser($user)->allows('view', $project);
    }

    /**
     * Determine whether the user can add members to the project or end them.
     */
    public function manage(User $user, ProposalLocation $project): bool
    {
        return Gate::forUser($user)->allows('update', $project);
    }
}
