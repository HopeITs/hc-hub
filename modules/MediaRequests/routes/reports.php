<?php

use Illuminate\Support\Facades\Route;
use Modules\MediaRequests\Models\MediaRequest;

/*
| Statistics, the activity log and HC_PACK. Loaded by MediaRequestsServiceProvider
| inside the auth + 2FA group. Statistics are for the team or the media manager (viewTeam); the log and the pack use the policy.
*/
Route::prefix('media-requests')->name('media-requests.')->group(function (): void {
    Route::livewire('stats', 'media-requests::reports.stats')
        ->can('viewTeam', MediaRequest::class)
        ->name('stats');

    Route::livewire('log', 'media-requests::reports.log')
        ->can('viewLog', MediaRequest::class)
        ->name('log');

    Route::livewire('pack', 'media-requests::pack.index')
        ->can('create', MediaRequest::class)
        ->name('pack');
});
