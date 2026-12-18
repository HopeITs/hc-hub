<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Support\Hr\EmployeeEquipment;

/**
 * The printable handover / clearance form: the employee, what they hold now
 * and what they returned, with a signature line for the employee and one for
 * the custody officer. It lists exactly what the viewer reads in the profile
 * tab (same reader, same scope), in the viewer's language, and never a price.
 */
final class EmployeeCustodyFormController extends Controller
{
    public function __invoke(EmployeeEquipment $equipment, int $employee): View
    {
        $viewer = Auth::user();
        $allowed = $viewer !== null && $equipment->canView($viewer, $employee);

        abort_if(! $allowed && ! Employee::query()->whereKey($employee)->exists(), 404);
        abort_unless($allowed, 403);

        $record = Employee::query()->with('city')->findOrFail($employee);

        return view('inventory::print.custody-form', [
            'employee' => $record,
            'current' => $equipment->current($viewer, $employee),
            'returned' => $equipment->returned($viewer, $employee),
        ]);
    }
}
