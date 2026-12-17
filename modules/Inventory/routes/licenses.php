<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Models\License;

/*
| The software licences register (one page). Loaded by
| InventoryServiceProvider inside the auth + 2FA group.
*/
Route::livewire('inventory/licenses', 'inventory::licenses.index')
    ->can('viewAny', License::class)
    ->name('inventory.licenses.index');
