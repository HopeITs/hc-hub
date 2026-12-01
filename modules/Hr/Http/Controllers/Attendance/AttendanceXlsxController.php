<?php

declare(strict_types=1);

namespace Modules\Hr\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Hr\Support\Attendance\PrintSelection;
use Modules\Hr\Support\Attendance\TimesheetXlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Monthly TimeSheet and Monthly Summary as an Excel workbook: the same selection, order and
 * scope as the print (PrintSelection), so a person can only get what they may see, and a month
 * that still has unanswered days or pending leave is refused the same way.
 */
class AttendanceXlsxController extends Controller
{
    public function __invoke(Request $request, PrintSelection $selection, TimesheetXlsx $workbook): StreamedResponse
    {
        $data = $selection->fromRequest($request);

        return $workbook->download($data['sheets'], $data['month'], $data['draft']);
    }
}
