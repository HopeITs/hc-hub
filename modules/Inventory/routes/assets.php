<?php

use Illuminate\Support\Facades\Route;
use Modules\Inventory\Http\Controllers\AssetFileDownloadController;
use Modules\Inventory\Models\Asset;

/*
| The asset register. Loaded by InventoryServiceProvider inside the
| auth + 2FA group.
*/
Route::livewire('inventory/assets', 'inventory::assets.index')
    ->can('viewAny', Asset::class)
    ->name('inventory.assets.index');

// `create` stays before every `{asset}` route.
Route::livewire('inventory/assets/create', 'inventory::assets.form')
    ->can('create', Asset::class)
    ->name('inventory.assets.create');

// No ->can(): the page answers 404 for an asset outside the user's cities, 403 for one they may not manage.
Route::livewire('inventory/assets/{asset}/edit', 'inventory::assets.form')
    ->whereNumber('asset')
    ->name('inventory.assets.edit');

// No ->can(): the page answers 404 for an asset outside the user's scope (Asset::visibleTo), 403 for one they may not view.
Route::livewire('inventory/assets/{asset}', 'inventory::assets.show')
    ->whereNumber('asset')
    ->name('inventory.assets.show');

// Access is decided in the controller: the asset's scope and policy, then the file's own owner and kind.
Route::get('inventory/assets/{asset}/files/{media}', AssetFileDownloadController::class)
    ->whereNumber(['asset', 'media'])
    ->name('inventory.assets.files.download');
