<?php

use Illuminate\Support\Facades\Route;

/*
| The policies: every signed-in employee reads them and searches what they
| say. HR adds, replaces and removes them from the index (PolicyFolder::canManage).
| Loaded by HrServiceProvider inside web + auth + 2FA.
*/
Route::prefix('hr/policies')->name('hr.policies.')->group(function (): void {
    Route::livewire('/', 'hr::policies.index')
        ->name('index');

    Route::livewire('{document}', 'hr::policies.show')
        ->whereNumber('document')
        ->name('show');
});
