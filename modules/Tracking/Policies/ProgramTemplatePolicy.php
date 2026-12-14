<?php

declare(strict_types=1);

namespace Modules\Tracking\Policies;

use Modules\Core\Models\User;
use Modules\Tracking\Models\ProgramTemplate;

/**
 * Program templates: the reusable templates of a program. Seen by the roles
 * holding report-templates.library, edited by the MEAL Manager alone.
 */
class ProgramTemplatePolicy
{
    /**
     * Determine whether the user can open the program template library.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('report-templates.library');
    }

    /**
     * Determine whether the user can open one program template.
     */
    public function view(User $user, ProgramTemplate $programTemplate): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Determine whether the user can build or edit program templates (and
     * the question bank): the MEAL Manager.
     */
    public function manage(User $user, ?ProgramTemplate $programTemplate = null): bool
    {
        return ReportTemplatePolicy::buildsTemplates($user);
    }
}
