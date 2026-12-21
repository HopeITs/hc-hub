<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Hr;

use App\Support\Modules\Contracts\EmployeeTabSource;
use Modules\Core\Models\User;

/**
 * The "Asset custody" tab on an employee's profile (I09 slice 2, decision D2):
 * what the person holds and held in the asset register. HR's page lists it
 * through the module registry and never names Inventory. Who sees it is
 * EmployeeEquipment::canView(), the same rule the print form uses.
 */
final class EmployeeEquipmentTab implements EmployeeTabSource
{
    public function __construct(private readonly EmployeeEquipment $equipment) {}

    public function key(): string
    {
        return 'asset-custody';
    }

    public function label(): string
    {
        return __('inventory.employee_tab.tab');
    }

    public function visibleTo(User $viewer, int $employeeId): bool
    {
        return $this->equipment->canView($viewer, $employeeId);
    }

    public function component(): string
    {
        return 'inventory::employees.equipment';
    }
}
