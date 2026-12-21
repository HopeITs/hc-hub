<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Models\Transfer;

/*
| The transfers register and one transfer's page. Loaded by
| InventoryServiceProvider inside the auth + 2FA group.
*/
Route::livewire('inventory/transfers', 'inventory::transfers.index')
    ->can('viewAny', Transfer::class)
    ->name('inventory.transfers.index');

// No ->can(): the page answers 404 for a transfer outside the user's cities (Transfer::visibleTo), 403 without `inventory.transfer`.
Route::livewire('inventory/transfers/{transfer}', 'inventory::transfers.show')
    ->whereNumber('transfer')
    ->name('inventory.transfers.show');
