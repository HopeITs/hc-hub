<?php

use Illuminate\Support\Facades\Route;

/*
| The media requests list. Loaded by MediaRequestsServiceProvider inside the
| auth + 2FA group.
*/
Route::prefix('media-requests')->name('media-requests.')->group(function (): void {
    Route::livewire('/', 'media-requests::requests.index')
        ->can('media-requests.view-own')
        ->name('index');
});
