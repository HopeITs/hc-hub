<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone signed in with the temporary password HR handed them changes it
 * before anything else (hc-hr, decided 2026-12-02): every page sends them to
 * the security page until they do. Any new password clears the flag
 * (User::booted()).
 *
 * Pages only. The Livewire updates of the security page itself, and of the
 * layout around it (the bell, the theme switch), keep working; no other page
 * loads, so no other component can be driven.
 */
class EnsurePasswordChanged
{
    /** Route names that stay open while the password is temporary. */
    private const Open = ['security.edit', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User
            || ! $user->must_change_password
            || $request->hasHeader('X-Livewire')
            || ! $request->isMethod('GET')
            || in_array($request->route()?->getName(), self::Open, true)) {
            return $next($request);
        }

        return redirect()->route('security.edit');
    }
}
