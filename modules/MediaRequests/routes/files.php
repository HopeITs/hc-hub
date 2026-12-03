<?php

use Illuminate\Support\Facades\Route;
use Modules\MediaRequests\Http\Controllers\RequestFileDownloadController;

/*
| Request files. Loaded by MediaRequestsServiceProvider inside the auth + 2FA
| group; access is decided by MediaRequestPolicy::view in the controller.
*/
Route::prefix('media-requests')->name('media-requests.')->group(function (): void {
    Route::get('showcase/{media}', [RequestFileDownloadController::class, 'showcase'])
        ->whereNumber('media')
        ->name('files.showcase');

    Route::get('{mediaRequest}/files/{media}', [RequestFileDownloadController::class, 'download'])
        ->whereNumber(['mediaRequest', 'media'])
        ->name('files.download');
});
