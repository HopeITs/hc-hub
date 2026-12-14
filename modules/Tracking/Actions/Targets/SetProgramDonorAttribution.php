<?php

declare(strict_types=1);

namespace Modules\Tracking\Actions\Targets;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Program;
use Modules\Tracking\Enums\DonorAttribution;
use Modules\Tracking\Policies\ReportTemplatePolicy;

/**
 * Set how a program combines one indicator's targets across donors
 * (contracts §12.4, D-40/D-46). Held by the MEAL Manager (ReportTemplatePolicy::buildsTemplates);
 * the change is logged on the program as `program.updated`.
 */
final class SetProgramDonorAttribution
{
    public function handle(Program $program, DonorAttribution $attribution): Program
    {
        $user = Auth::user();

        if ($user === null || ! ReportTemplatePolicy::buildsTemplates($user)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($program, $attribution): Program {
            $locked = Program::query()->whereKey($program->getKey())->lockForUpdate()->firstOrFail();
            $locked->fill(['donor_attribution' => $attribution])->save();

            return $locked;
        });
    }
}
