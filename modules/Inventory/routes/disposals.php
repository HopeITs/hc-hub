<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\DisposalFileDownloadController;
use Modules\Inventory\Models\Disposal;

/*
| Disposals and sales with approval (I13). Loaded by InventoryServiceProvider
| inside the auth + 2FA group. `?request=<asset id>` opens the request dialog.
*/
Route::livewire('inventory/disposals', 'inventory::disposals.index')
    ->can('viewAny', Disposal::class)
    ->name('inventory.disposals.index');

// Access is decided in the controller: the disposal's scope and policy, then the file's own owner.
Route::get('inventory/disposals/{disposal}/files/{media}', DisposalFileDownloadController::class)
    ->whereNumber(['disposal', 'media'])
    ->name('inventory.disposals.files.download');
