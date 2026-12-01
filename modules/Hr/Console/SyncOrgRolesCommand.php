<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Modules\Hr\Support\Access\OrgRoleSync;

/**
 * Nightly: bring every active employee's HR roles in line with the org chart and their running
 * contracts (Modules\Hr\Support\Access\OrgRoleSync). Tracking roles are never touched.
 */
class SyncOrgRolesCommand extends Command
{
    protected $signature = 'access:sync-org-roles';

    protected $description = 'Give or take the HR employee/manager roles and suspend HR raised roles without a running contract';

    public function handle(OrgRoleSync $sync): int
    {
        $totals = $sync->syncAll();

        $this->components->info(sprintf(
            'Users changed: %d given a role, %d lost manager, %d suspended, %d restored.',
            $totals['added'],
            $totals['removed'],
            $totals['suspended'],
            $totals['restored'],
        ));

        return self::SUCCESS;
    }
}
