<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardMeetingIcs;

/**
 * "Add to calendar": the meeting as an .ics file, for whoever may see the board's meetings.
 */
class BoardMeetingIcsController extends Controller
{
    public function __invoke(Request $request, BoardMeeting $meeting, BoardAccess $access): Response
    {
        abort_unless($access->canView($request->user()), 403);

        return response(BoardMeetingIcs::make($meeting), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.BoardMeetingIcs::fileName($meeting).'"',
        ]);
    }
}
