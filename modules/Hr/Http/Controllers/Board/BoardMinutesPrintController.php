<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Hr\Models\BoardMeeting;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardMinutesView;

/**
 * The minutes as a printable page. A member reads published minutes; the chair
 * and the secretary also read the draft (marked as one on the sheet). Old
 * minutes brought in from before the system open their own file instead.
 */
class BoardMinutesPrintController extends Controller
{
    public function __invoke(Request $request, BoardMeeting $meeting, BoardAccess $access): View|RedirectResponse
    {
        $user = $request->user();

        abort_unless($access->canView($user), 403);
        abort_unless($meeting->isPublished() || $access->canSeeDraft($user), 403);
        abort_if($meeting->isCancelled(), 404);

        if ($meeting->isArchive()) {
            return redirect()->route('hr.board.meetings.archive', ['meeting' => $meeting->id]);
        }

        return view('hr::print.board.minutes', BoardMinutesView::data($meeting));
    }
}
