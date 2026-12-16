<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Models\Asset;

/*
| The asset register. Loaded by InventoryServiceProvider inside the
| auth + 2FA group.
*/
Route::livewire('inventory/assets', 'inventory::assets.index')
    ->can('viewAny', Asset::class)
    ->name('inventory.assets.index');
