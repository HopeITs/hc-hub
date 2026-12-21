<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\EmployeeCustodyFormController;

/*
| The handover / clearance form of one employee's custody (I09 slice 2). No
| permission middleware fits: who may open it depends on the employee in the
| URL, so the controller asks EmployeeEquipment::canView() first (403, or 404
| for an employee that does not exist). Loaded by InventoryServiceProvider
| inside the auth + 2FA group.
*/
Route::get('inventory/employees/{employee}/custody-form', EmployeeCustodyFormController::class)
    ->whereNumber('employee')
    ->name('inventory.employees.custody-form');
