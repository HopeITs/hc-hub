<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Access\ViewAsRole as ViewAs;
use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies "View as role" (App\Support\Access\ViewAsRole) to the request.
 *
 * In the `web` group right after EnsureAccountIsActive, so it runs before any
 * page, policy, Livewire update (/livewire/update is a `web` route) or Desk
 * catalogue reads the user's roles. While the session names a role the
 * signed-in user really holds, the user model is narrowed to it; a role they
 * no longer hold ends the switch silently.
 */
final class ViewAsRole
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $roleId = $request->session()->get(ViewAs::SessionKey);

        if (! is_numeric($roleId)) {
            ViewAs::restore($user);

            return $next($request);
        }

        if (ViewAs::narrow($user, (int) $roleId) === null) {
            $request->session()->forget(ViewAs::SessionKey);
        }

        return $next($request);
    }
}
