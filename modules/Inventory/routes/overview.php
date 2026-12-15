<?php

use Illuminate\Support\Facades\Route;

/*
| The inventory overview. Loaded by InventoryServiceProvider inside the
| auth + 2FA group.
*/
Route::livewire('inventory', 'inventory::overview.index')
    ->can('inventory.view-own')
    ->name('inventory.overview');
