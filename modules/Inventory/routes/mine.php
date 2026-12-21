<?php

use Illuminate\Support\Facades\Route;

/*
| "My equipment": what the signed-in employee holds, with confirm receipt and
| report a problem. No employee in the URL: the page reads it from the user.
| Loaded by InventoryServiceProvider inside the auth + 2FA group.
*/
Route::livewire('inventory/mine', 'inventory::mine.index')
    ->can('inventory.view-own')
    ->name('inventory.mine');
