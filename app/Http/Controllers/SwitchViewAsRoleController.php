<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SwitchViewAsRoleRequest;
use App\Support\Access\ViewAsRole;
use Illuminate\Http\RedirectResponse;

class SwitchViewAsRoleController extends Controller
{
    /**
     * See the hub as one of the signed-in user's own roles, or as all of them
     * again (no role), and go back to the same page.
     *
     * Kept in the session only (App\Support\Access\ViewAsRole), so signing
     * out ends it; the ViewAsRole middleware applies it from the next request.
     */
    public function __invoke(SwitchViewAsRoleRequest $request): RedirectResponse
    {
        $roleId = $request->validated('role_id');

        if ($roleId === null) {
            $request->session()->forget(ViewAsRole::SessionKey);
        } else {
            $request->session()->put(ViewAsRole::SessionKey, (int) $roleId);
        }

        return redirect()->back();
    }
}
