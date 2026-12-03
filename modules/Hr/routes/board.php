<?php

use Illuminate\Support\Facades\Route;
use Modules\Hr\Http\Controllers\Board\BoardArchiveFileController;
use Modules\Hr\Http\Controllers\Board\BoardMeetingIcsController;
use Modules\Hr\Http\Controllers\Board\BoardMinutesPrintController;

/*
| The board's meetings: the list, a meeting (attendance, minutes, follow-ups),
| the old minutes brought in from before the system, the printable minutes,
| an archived file and the calendar invitation. Who may open them is decided
| by Modules\Hr\Support\Board\BoardAccess (members, chair, secretary), so the
| pages and controllers check it themselves.
| Loaded by HrServiceProvider inside the auth + 2FA group.
*/
Route::prefix('hr/board/meetings')->name('hr.board.meetings.')->group(function (): void {
    Route::livewire('/', 'hr::board.index')->name('index');

    Route::livewire('{meeting}', 'hr::board.show')
        ->whereNumber('meeting')
        ->name('show');

    Route::get('{meeting}/print', BoardMinutesPrintController::class)
        ->whereNumber('meeting')
        ->middleware('throttle:30,1')
        ->name('print');

    Route::get('{meeting}/archive', BoardArchiveFileController::class)
        ->whereNumber('meeting')
        ->middleware('throttle:30,1')
        ->name('archive');

    Route::get('{meeting}/ics', BoardMeetingIcsController::class)
        ->whereNumber('meeting')
        ->middleware('throttle:30,1')
        ->name('ics');
});
