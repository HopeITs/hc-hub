<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Modules\Hr\Actions\Recruitment\ApprovalSuccession;
use Modules\Hr\Support\Access\OrgRoleSync;
use Modules\Hr\Support\Access\SeatSuccession;

/**
 * Nightly, after the contract runs (21:30–21:50): bring every active
 * employee's HR roles in line with the org chart and their running contracts
 * (OrgRoleSync), give a position's raised roles to whoever took it over, then
 * hand what people who left still held (items to hand over or take back,
 * their place in the delivery list, the recruitment approvals waiting on
 * them) to whoever holds their position now (SeatSuccession,
 * ApprovalSuccession). Tracking roles are never touched.
 */
class SyncOrgRolesCommand extends Command
{
    protected $signature = 'access:sync-org-roles';

    protected $description = 'Align HR roles with the org chart and contracts, and hand what people who left held to whoever took their position';

    public function handle(OrgRoleSync $sync, SeatSuccession $succession, ApprovalSuccession $approvals): int
    {
        $totals = $sync->syncAll();

        $this->components->info(sprintf(
            'Users changed: %d given a role, %d lost manager, %d suspended, %d restored, %d inherited a role with their position.',
            $totals['added'],
            $totals['removed'],
            $totals['suspended'],
            $totals['restored'],
            $totals['inherited'],
        ));

        $moved = $succession->handOverOpenWork() + [
            'recruitment approvals' => $approvals->handOverOpenSteps(),
            'HR told of absent approvers' => $approvals->tellHrOfAbsentApprovers(),
        ];

        $this->table(['Handed over', 'Count'], collect($moved)->map(fn (int $count, string $kind): array => [$kind, $count])->values()->all());

        return self::SUCCESS;
    }
}
