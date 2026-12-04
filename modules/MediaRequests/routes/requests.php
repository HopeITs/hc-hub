<?php

use Illuminate\Support\Facades\Route;
use Modules\MediaRequests\Models\MediaRequest;

/*
| The media requests pages. Loaded by MediaRequestsServiceProvider inside the
| auth + 2FA group. The policy decides per request who may open or edit one.
*/
Route::prefix('media-requests')->name('media-requests.')->group(function (): void {
    Route::livewire('/', 'media-requests::requests.index')
        ->can('media-requests.view-own')
        ->name('index');

    Route::livewire('approvals', 'media-requests::requests.approvals')
        ->can('media-requests.view-own')
        ->name('approvals');

    Route::livewire('drive', 'media-requests::drive.index')
        ->can('media-requests.view-own')
        ->name('drive');

    Route::livewire('proofreader', 'media-requests::proofreader.index')
        ->can('media-requests.view-own')
        ->name('proofreader');

    Route::livewire('board', 'media-requests::requests.board')
        ->can('viewTeam', MediaRequest::class)
        ->name('board');

    Route::livewire('create', 'media-requests::requests.form')
        ->can('create', MediaRequest::class)
        ->name('create');

    Route::livewire('{mediaRequest}', 'media-requests::requests.show')
        ->whereNumber('mediaRequest')
        ->can('view', 'mediaRequest')
        ->name('show');

    Route::livewire('{mediaRequest}/edit', 'media-requests::requests.form')
        ->whereNumber('mediaRequest')
        ->can('update', 'mediaRequest')
        ->name('edit');
});
