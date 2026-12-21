<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Models\SimLine;

/*
| The SIM lines register and its plan catalogue (one page). Loaded by
| InventoryServiceProvider inside the auth + 2FA group.
*/
Route::livewire('inventory/sims', 'inventory::sims.index')
    ->can('viewAny', SimLine::class)
    ->name('inventory.sims.index');
