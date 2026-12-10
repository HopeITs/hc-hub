<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * The component sheet (/_ui): every shared x-ui component in every state, laid
 * out section by section like hc-hr's own sheet, so the two can be compared
 * side by side (UI unification phase 2, docs/hub-unification/08-ui-unification.md).
 * A developer tool: local and testing only, a plain 404 anywhere else.
 */
class UiSheetController extends Controller
{
    public function __invoke(): View
    {
        abort_unless(app()->environment('local', 'testing'), 404);

        /* One error, shared like the session's, so the invalid field shows: the x-ui fields read the shared $errors. */
        view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['sheet.email' => 'Enter a valid email address.'])));

        return view('ui-sheet');
    }
}
