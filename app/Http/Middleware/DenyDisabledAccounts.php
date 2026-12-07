<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Horizon and Log Viewer run on their own `web` stack, outside the Filament panel, so nothing there
 * re-checks User::canAccessPanel(). A session opened before the account was deactivated would still
 * pass the permission checks. This runs before any gate (and any Gate::before hook), on the UI and
 * the API routes of both tools.
 */
class DenyDisabledAccounts
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user instanceof User && $user->isLoginDisabled(), 403);

        return $next($request);
    }
}
