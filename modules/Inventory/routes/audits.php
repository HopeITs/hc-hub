<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\AuditExportController;
use Modules\Inventory\Models\Audit;

/*
| The stock-take audits (I14). Loaded by InventoryServiceProvider inside the
| auth + 2FA group. `viewAny` answers 403 to someone with no `inventory.audit`
| at all; the pages and the export then read the audit through
| Audit::visibleTo, so another city's audit (or a forged id) is a 404, and
| `view` is checked on the one they find.
*/
Route::livewire('inventory/audits', 'inventory::audits.index')
    ->can('viewAny', Audit::class)
    ->name('inventory.audits.index');

Route::livewire('inventory/audits/{audit}', 'inventory::audits.show')
    ->whereNumber('audit')
    ->can('viewAny', Audit::class)
    ->name('inventory.audits.show');

// A plain download (never opened in a Desk tab): the same gate as the page.
Route::get('inventory/audits/{audit}/export', AuditExportController::class)
    ->whereNumber('audit')
    ->can('viewAny', Audit::class)
    ->name('inventory.audits.export');
